// CaptainCore v3 — Domains / DNS / Email real-data layer (mixin).
// Overrides openDomain() to load the real bundle and realDomainVals() replaces
// the design's mock bindings inside computeDomain when hydrated.
//
// Contract (audited from v1):
//   GET  /domain/{id}                → { provider:{nameservers,contacts,locked,whois_privacy,status},
//                                        accounts[], connected_sites[], details:{mailgun_id,mailgun_zone,
//                                        mailgun_forwarding_id,…} }
//   GET  /dns/{id}                   → { records:[Constellix records], nameservers[] } | {code:'no_zone'}
//   POST/PUT/DELETE /dns/{id}/records[/{rid}] — per-record CRUD ({id} = CaptainCore domain_id;
//        the v1 bulk endpoint instead keys on the Constellix remote_id — deliberately not used here).
//        value shapes: A/AAAA/ANAME/CNAME/TXT/SPF [{value}], MX [{server,priority}],
//        SRV [{host,priority,weight,port}], HTTP url-string.
//   POST /domain/{id}/activate-dns-zone · GET /domains/{id}/zone (BIND export)
//   GET  /domain/{id}/lock_{on|off} | /privacy_{on|off} | /auth_code
//   POST /domain/{id}/nameservers { nameservers:[…] } · /contacts { contacts:{…} }
//   POST /domain/{id}/activate-forward-email (409 mx_conflict → re-post {overwrite_mx:true})
//   GET/POST/DELETE /domain/{id}/email-forwards[/{alias_id}] · GET /email-forwarding/status
//   GET  /domain/{id}/mailgun · POST /mailgun/setup {domain} · POST /mailgun/verify · GET /mailgun/events
//   GET  /domain/{id}/mailgun/usage?period=day|month|year → { totals:{sent,delivered,failed,delivery_rate},
//        series:[{time,label,sent,received,delivered,failed}] } (Mailgun stats/total, 10-min transient)
//   DELETE /domains/{id} — domain record + linked DNS / forwarding / Mailgun zones
// Known contract gaps (STATUS.md): no expiry/auto-renew anywhere; /domains/ list has no account names.
// DNS edits stage locally (design behavior) and commit per-record on Save.

Object.assign(Component.prototype, {

  openDomain(id) {
    id = String(id); // DOMAINS ids are strings; callers like chat pass numbers
    this.setState({ route: 'domain', domainId: id, domTab: 'dns', paletteOpen: false,
      dnsRecs: this._hydrated ? [] : this.DNS_RECS.map(r => ({ ...r })),
      dnsDirty: false, dnsDel: [], dnsEdit: 0, dnsProv: 'constellix',
      fwds: this._hydrated ? [] : this.FWDS.map(f => ({ ...f })), fwdAlias: '', fwdDest: '',
      fwdEdit: '', fwdEA: '', fwdED: '', fwdSaving: false,
      mgSuppOpen: false, mgDeployOpen: false, mgDepQ: '', mgDepTarget: null, mgDepFrom: '', mgDepBusy: false,
      mgSub: 'mg',
      reg: { auto: false, lock: false, priv: false } });
    if (this._hydrated) this.loadDomainDetail(id);
  },

  loadDomainDetail(id) {
    const dom = this._domain = { domainId: id, info: null, infoErr: '', dns: null, dnsErr: '',
      noZone: false, dnsLoading: true, saving: false, forwards: null, fwdStatus: null,
      fwdLoading: false, fwdErr: '', mailgun: null, mgLoading: false, mgErr: '', mgEvents: null,
      mgUsage: null, mgUsagePeriod: 'day', mgUsageLoading: false, mgUsageErr: '',
      suppType: 'bounces', suppItems: null, suppLoading: false, suppErr: '' };
    const bump = () => { if (this._domain === dom) this.setState({}); };
    this.api('/domain/' + id).then(info => {
      if (this._domain !== dom) return;
      dom.info = info || {};
      const p = info && info.provider;
      if (p && !p.errors) this.setState({ reg: { auto: false, lock: p.locked === 'on', priv: p.whois_privacy === 'on' } });
      bump();
      // Setup / activate / delete all land here while the user is still on a
      // lazy tab. The tab click is what normally loads Mailgun / forwards, so
      // without this the sending (and forwarding) panel renders empty until
      // you leave and come back.
      this.hydrateDomainTab();
    }).catch(() => { dom.infoErr = 'Could not load domain details.'; bump(); });
    this.loadDnsZone();
  },

  // Load the currently visible domain tab's secondary payload. DNS is fetched
  // unconditionally from loadDomainDetail; sending and forwarding wait for a
  // tab click — except when the domain record itself just changed underneath.
  hydrateDomainTab() {
    const tab = this.state.domTab;
    if (tab === 'sending') this.loadMailgun();
    else if (tab === 'forwarding') this.loadForwards();
  },

  // Tab clicks double as a background re-check. Records change from
  // elsewhere (the Sending tab, another session, a customer's DNS host), so
  // a panel opened minutes ago is often stale. What is on screen stays put
  // until the fresh payload lands.
  refreshDomainTab(id) {
    if (id === 'dns') this.loadDnsZone(true);
    else if (id === 'forwarding') this.loadForwards();
    else if (id === 'sending') this.recheckMailgun();
  },

  // Unsaved DNS work a reload would throw away.
  dnsHasStaged() {
    const s = this.state;
    return !!(s.dnsDirty || s.dnsEdit || (s.dnsDel || []).length
      || (s.dnsRecs || []).some(r => r.isNew || r.edited || r.deleted));
  },

  // quiet: keep the current rows up (no notice, no skeleton), stay silent on
  // failure, and back off whenever edits are staged — checked again when the
  // response lands, since the user may have started editing meanwhile.
  // The editor drives either provider: Constellix (live) or the operator-only
  // Route 53 replica, which answers the same record shape at /dns/{id}/route53
  // (string record ids = base64url "TYPE|name"; app/DnsReplica.php).
  // prov: pass it when the state update that sets it may not have landed yet.
  dnsIsR53(prov) { return (prov || this.state.dnsProv) === 'route53'; },
  dnsBase(dom, prov) { return '/dns/' + dom.domainId + (this.dnsIsR53(prov) ? '/route53' : ''); },

  // Switching provider throws away staged edits, so ask first.
  async dnsSwitchProv(prov) {
    if (prov === (this.state.dnsProv || 'constellix')) return;
    if (this.dnsHasStaged() && !(await this.uiConfirm('Discard unsaved DNS changes?'))) return;
    this.setState({ dnsProv: prov, dnsRecs: [], dnsDel: [], dnsDirty: false, dnsEdit: 0, dnsESubs: null });
    this.loadDnsZone(false, '', prov);
  },

  // Copy (or re-copy) the zone from Constellix to Route 53. Re-copying
  // replaces anything edited on the Route 53 side.
  async dnsR53Sync() {
    const dom = this._domain;
    if (!dom || dom.saving) return;
    if (!dom.noReplica && !(await this.uiConfirm('Copy this zone from Constellix to Route 53 again? Edits made on the Route 53 side are replaced.'))) return;
    dom.saving = true; dom.dnsErr = ''; this.setState({});
    this.api('/dns/' + dom.domainId + '/route53/sync', { method: 'POST', body: {} }).then(res => {
      if (this._domain !== dom) return;
      dom.saving = false;
      const err = res && res.code ? (res.message || 'The copy to Route 53 failed.') : '';
      if (!err) this.toast('Copied to Route 53' + (res.changes ? ' (' + res.changes + ' change' + (res.changes === 1 ? '' : 's') + ')' : ', already in step'), { kind: 'success' });
      this.loadDnsZone(false, err);
    }).catch(() => { if (this._domain === dom) { dom.saving = false; dom.dnsErr = 'The copy to Route 53 failed.'; this.setState({}); } });
  },

  loadDnsZone(quiet, keepErr, provArg) {
    const dom = this._domain;
    if (!dom) return;
    const blocked = () => dom.dnsLoading || dom.saving || this.dnsHasStaged();
    if (quiet && blocked()) return;
    const prov = provArg || this.state.dnsProv || 'constellix';
    if (!quiet) { dom.dnsLoading = true; dom.noZone = false; dom.noReplica = false; dom.dnsErr = ''; this.setState({}); }
    this.api(this.dnsBase(dom, prov)).then(z => {
      if (this._domain !== dom || (this.state.dnsProv || 'constellix') !== prov) return;
      if (quiet && blocked()) return;
      dom.dnsLoading = false;
      if (z && z.code === 'no_zone') { dom.noZone = true; this.setState({ dnsRecs: [], dnsDel: [], dnsDirty: false }); return; }
      if (z && z.code === 'no_replica') { dom.noReplica = true; dom.r53 = null; this.setState({ dnsRecs: [], dnsDel: [], dnsDirty: false }); return; }
      dom.r53 = prov === 'route53' && z ? z : null;
      if (!z || !Array.isArray(z.records)) { if (!quiet) { dom.dnsErr = (z && z.message) || 'Could not load DNS records.'; this.setState({}); } return; }
      dom.dns = z; dom.noZone = false; dom.dnsErr = keepErr || '';
      this.setState({ dnsRecs: z.records.map(r => this.dnsRowFromApi(r)), dnsDel: [], dnsDirty: false, dnsEdit: 0 });
    }).catch(() => { if (this._domain === dom && !quiet) { dom.dnsLoading = false; dom.dnsErr = 'Could not load DNS records.'; this.setState({}); } });
  },

  // Structured sub-values ride on `subs` (the legacy editor's per-value model:
  // MX priority/server pairs, TXT/A/… round-robin value lists) while `value`
  // stays the joined display string. Editing multi-value types operates on
  // subs — so a TXT value CONTAINING a comma survives, which the old
  // join-then-split-on-comma round trip corrupted.
  dnsRowFromApi(r) {
    const type = String(r.type || '').toUpperCase();
    const v = r.value;
    let value, subs = null;
    if (type === 'MX') {
      subs = (Array.isArray(v) ? v : []).map(x => ({ priority: String(x.priority == null ? 10 : x.priority), server: x.server || '' }));
      value = subs.map(x => x.priority + ' ' + x.server).join(', ');
    } else if (type === 'SRV') {
      subs = (Array.isArray(v) ? v : []).map(x => ({ priority: String(x.priority || 0), weight: String(x.weight || 0), port: String(x.port || 0), host: x.host || '' }));
      value = subs.map(x => [x.priority, x.weight, x.port, x.host].join(' ')).join(', ');
    } else if (type === 'HTTP') {
      value = (v && v.url) || '';
    } else if (Array.isArray(v)) {
      subs = v.map(x => ({ value: String(x.value == null ? '' : x.value) }));
      value = subs.map(x => x.value).join(', ');
    } else {
      value = String(v == null ? '' : v);
    }
    return { uid: r.id, recId: r.id, type, name: r.name || '@', value, subs, ttl: String(r.ttl == null ? 3600 : r.ttl),
      note: r.note || '', hasNote: !!r.note };
  },

  // Single-value types keep the plain input; everything else edits sub-rows.
  DNS_SINGLE_TYPES: ['CNAME', 'HTTP'],

  // Editable copy of a row's sub-values (each with a stable suid so the
  // ref-seeded inputs survive row removal without index reuse corrupting
  // neighbours). Rows born from zone import / the add bar have no subs yet —
  // parse their display string once.
  dnsSubsFor(r) {
    if (this.DNS_SINGLE_TYPES.includes(r.type)) return null;
    let base = r.subs;
    if (!base || !base.length) {
      const parsed = this.dnsValueForApi(r.type, r.value);
      base = (Array.isArray(parsed) ? parsed : []).map(x => typeof x === 'object'
        ? Object.fromEntries(Object.entries(x).map(([k, val]) => [k, String(val == null ? '' : val)]))
        : { value: String(x) });
    }
    if (!base.length) base = [r.type === 'MX' ? { priority: '10', server: '' } : r.type === 'SRV' ? { priority: '0', weight: '0', port: '0', host: '' } : { value: '' }];
    this._suid = (this._suid || 0);
    return base.map(x => ({ ...x, suid: 's' + (++this._suid) }));
  },

  // Drop empty sub-rows; keep field strings (API conversion happens on save).
  dnsCleanSubs(subs) {
    return (subs || []).filter(x => ((x.server != null ? x.server : (x.host != null ? x.host : x.value)) || '').trim() !== '')
      .map(({ suid, ...rest }) => rest);
  },

  // Sub-values for a row WITHOUT editor suids — the row's own subs when it
  // has them, else its display string parsed once (rows from the add bar /
  // zone import carry only `value`).
  dnsSubsPlain(r) {
    if (r.subs && r.subs.length) return r.subs.map(({ suid, ...rest }) => rest);
    const parsed = this.dnsValueForApi(r.type, r.value);
    return (Array.isArray(parsed) ? parsed : []).map(x => typeof x === 'object'
      ? Object.fromEntries(Object.entries(x).map(([k, val]) => [k, String(val == null ? '' : val)]))
      : { value: String(x) });
  },

  DNS_TYPES: ['A', 'AAAA', 'ANAME', 'CNAME', 'MX', 'TXT', 'SPF', 'SRV', 'HTTP'],
  // Route 53 has no ANAME or HTTP redirect, and SPF is obsolete (use TXT);
  // it adds the types its API accepts in presentation format (CAA, NS for a
  // delegated subdomain, HTTPS/SVCB, TLSA, SSHFP, NAPTR, DS).
  DNS_TYPES_R53: ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA', 'NS', 'PTR', 'HTTPS', 'SVCB', 'TLSA', 'SSHFP', 'NAPTR', 'DS'],
  dnsTypes() { return this.dnsIsR53() ? this.DNS_TYPES_R53 : this.DNS_TYPES; },
  DNS_TYPE_BG: { A: 'var(--brand-soft)', AAAA: 'var(--brand-soft)', MX: 'var(--warn-soft)', TXT: 'var(--ok-soft)', SPF: 'var(--ok-soft)' },

  dnsBlankSub(type) {
    return type === 'MX' ? { priority: '10', server: '' }
      : type === 'SRV' ? { priority: '0', weight: '0', port: '0', host: '' } : { value: '' };
  },

  dnsNewSub(type) {
    this._suid = (this._suid || 0) + 1;
    return { ...this.dnsBlankSub(type), suid: 's' + this._suid };
  },

  dnsPatchRow(uid, patch) {
    this.setState(st => ({ dnsRecs: (st.dnsRecs || []).map(x => x.uid === uid
      ? { ...x, ...(typeof patch === 'function' ? patch(x) : patch) } : x) }));
  },

  dnsRowIsEmpty(r) {
    if (this.DNS_SINGLE_TYPES.includes(r.type)) return !String(r.value || '').trim();
    return this.dnsCleanSubs(r.subs).length === 0;
  },

  // Sub-value editor rows (MX pairs, SRV quads, round-robin value lists) over
  // any subs list: update(fn) stores fn(list). Inputs seed via suid-keyed
  // refs — the DC runtime keys list items by index and binds value like
  // defaultValue, so removing a middle row would otherwise leave stale text
  // in reused DOM nodes.
  dnsSubRowVals(subs, update) {
    const list = subs || [];
    return list.map((sub, i) => {
      const set = (k, v) => update(l => l.map((x, j) => j === i ? { ...x, [k]: v } : x));
      const seed = val => el => { if (el && el._suid !== sub.suid) { el._suid = sub.suid; el.value = val == null ? '' : val; } };
      return {
        isMx: 'server' in sub, isSrv: 'host' in sub, isVal: 'value' in sub,
        refPriority: seed(sub.priority), onPriority: e => set('priority', e.target.value),
        refWeight: seed(sub.weight), onWeight: e => set('weight', e.target.value),
        refPort: seed(sub.port), onPort: e => set('port', e.target.value),
        refServer: seed(sub.server), onServer: e => set('server', e.target.value),
        refHost: seed(sub.host), onHost: e => set('host', e.target.value),
        refValue: seed(sub.value), onValue: e => set('value', e.target.value),
        canRemove: list.length > 1,
        remove: () => update(l => l.filter((_, j) => j !== i))
      };
    });
  },

  // The record editor's bindings (legacy DNS table semantics, shared by the
  // demo shell and the real zone):
  //   · an existing row opens in place on click (Done / Cancel);
  //   · Delete strikes the row through and turns into Undo — nothing leaves
  //     the list until Save, so a mis-click costs one more click;
  //   · Add record appends a blank row that STAYS in edit mode (own type
  //     picker, name, values, TTL, ✕) — press it as often as you like.
  // Row inputs seed through uid-keyed refs (index-keyed list, see above).
  dnsEditorVals(s) {
    const q = (s.ddQ || '').trim().toUpperCase();
    const seq = s.dnsEditSeq || 0;
    const seedKey = (key, val) => el => { if (el && el._dnsKey !== key) { el._dnsKey = key; el.value = val == null ? '' : val; } };
    const rows = (s.dnsRecs || []).map(r => {
      const isNew = !!r.isNew;
      const editing = isNew || s.dnsEdit === r.uid;
      const base = { ...r, bg: this.DNS_TYPE_BG[r.type] || 'var(--panel-2)',
        isNew, notNew: !isNew, editing, notEditing: !editing,
        deco: r.deleted ? 'line-through' : 'none',
        fg: r.deleted ? 'var(--bad)' : 'var(--ink)',
        vfg: r.deleted ? 'var(--bad)' : 'var(--ink-dim)',
        rowBg: r.deleted ? 'var(--panel-2)' : 'transparent',
        delLabel: r.deleted ? 'Undo' : 'Delete',
        startEdit: () => { if (r.deleted) return;
          this.setState(st => ({ dnsEdit: r.uid, dnsEditSeq: (st.dnsEditSeq || 0) + 1, dnsEN: r.name, dnsEV: r.value, dnsETtl: r.ttl, dnsESubs: this.dnsSubsFor(r) })); },
        del: e => { e.stopPropagation(); this.dnsPatchRow(r.uid, x => ({ deleted: !x.deleted })); } };
      if (!editing) return base;
      if (isNew) {
        const single = this.DNS_SINGLE_TYPES.includes(r.type);
        const update = fn => this.dnsPatchRow(r.uid, x => ({ subs: fn(x.subs || []) }));
        return { ...base, isSingle: single, isMulti: !single,
          refName: seedKey(r.uid + ':n', r.name), onName: e => this.dnsPatchRow(r.uid, { name: e.target.value }),
          refValue: seedKey(r.uid + ':v', r.value), onValue: e => this.dnsPatchRow(r.uid, { value: e.target.value }),
          refTtl: seedKey(r.uid + ':t', r.ttl), onTtl: e => this.dnsPatchRow(r.uid, { ttl: e.target.value }),
          subRows: single ? [] : this.dnsSubRowVals(r.subs, update),
          addSub: () => update(l => [...l, this.dnsNewSub(r.type)]),
          // Per-row type picker: a fixed overlay anchored to the chip
          // (ddToggleAt), so the records card's overflow clip cannot cut it.
          ddOpen: s.ddOpen === 'dnsT:' + r.uid,
          ddToggle: e => this.ddToggleAt('dnsT:' + r.uid, e),
          ddOpts: this.dnsTypes().filter(t => !q || t.includes(q)).map(t => ({ label: t,
            mark: t === r.type ? '✓' : '', bg: t === r.type ? 'var(--brand-soft)' : 'transparent',
            pick: () => {
              if (t !== r.type) this.dnsPatchRow(r.uid, { type: t, value: '', subs: this.DNS_SINGLE_TYPES.includes(t) ? null : [this.dnsNewSub(t)] });
              this.setState({ ddOpen: '', ddQ: '' }); } })),
          remove: () => this.setState(st => ({ dnsRecs: (st.dnsRecs || []).filter(x => x.uid !== r.uid), ddOpen: '' })) };
      }
      const k = r.uid + ':' + seq;
      const update = fn => this.setState(st => ({ dnsESubs: fn(st.dnsESubs || []) }));
      return { ...base, isSingle: !s.dnsESubs, isMulti: !!s.dnsESubs,
        refName: seedKey(k + ':n', s.dnsEN), onName: e => this.setState({ dnsEN: e.target.value }),
        refValue: seedKey(k + ':v', s.dnsEV), onValue: e => this.setState({ dnsEV: e.target.value }),
        refTtl: seedKey(k + ':t', s.dnsETtl), onTtl: e => this.setState({ dnsETtl: e.target.value }),
        subRows: this.dnsSubRowVals(s.dnsESubs, update),
        addSub: () => update(l => [...l, this.dnsNewSub(r.type)]) };
    });
    return {
      dnsRows: rows,
      dnsDirty: !!s.dnsDirty || rows.some(r => r.isNew || r.edited || r.deleted),
      dnsEditDone: () => this.setState(st => {
        const subs = st.dnsESubs ? this.dnsCleanSubs(st.dnsESubs) : null;
        return { dnsRecs: st.dnsRecs.map(x => x.uid !== st.dnsEdit ? x
          : (subs && subs.length)
            ? { ...x, name: st.dnsEN.trim() || '@', subs, value: this.dnsSubsToText(x.type, subs), ttl: st.dnsETtl.trim() || '3600', edited: !!x.recId }
            : { ...x, name: st.dnsEN.trim() || '@', ...(st.dnsESubs ? {} : { value: st.dnsEV.trim() || x.value }), ttl: st.dnsETtl.trim() || '3600', edited: !!x.recId }),
          dnsEdit: 0, dnsESubs: null, dnsDirty: true };
      }),
      dnsEditCancel: () => this.setState({ dnsEdit: 0, dnsESubs: null }),
      addRec: () => {
        this._nuid = (this._nuid || 0) + 1;
        const row = { uid: 'n' + Date.now() + '-' + this._nuid, isNew: true, type: 'A', name: '', value: '', subs: [this.dnsNewSub('A')], ttl: '3600' };
        this.setState(st => ({ dnsRecs: [...(st.dnsRecs || []), row] }));
      }
    };
  },

  // Legacy groupDNS() port. Constellix keeps ONE record per name+type and
  // stacks the values inside it, so a second TXT "@" (or A / MX / …) row must
  // fold into the existing row rather than POST as a new record — the API
  // rejects the duplicate. Every multi-value type groups; CNAME/HTTP are
  // single by definition. Later rows merge into the first row with the same
  // key: values append, the survivor is marked edited when it exists at
  // Constellix, and a swallowed row that had its own record id is queued for
  // deletion (the legacy editor only dropped it locally).
  dnsGroupRecs(recs, del) {
    const key = r => r.type + '|' + (String(r.name || '@').trim().toLowerCase() || '@');
    const out = []; const byKey = {}; const extraDel = [];
    (recs || []).forEach(r => {
      if (this.DNS_SINGLE_TYPES.includes(r.type)) { out.push(r); return; }
      const k = key(r); const t = byKey[k];
      if (!t) { byKey[k] = r; out.push(r); return; }
      const subs = this.dnsCleanSubs([...this.dnsSubsPlain(t), ...this.dnsSubsPlain(r)]);
      const merged = { ...t, subs, value: this.dnsSubsToText(t.type, subs), edited: !!t.recId };
      byKey[k] = merged; out[out.indexOf(t)] = merged;
      if (r.recId) extraDel.push(r.recId);
    });
    return { recs: out, del: [...(del || []), ...extraDel] };
  },

  dnsSubsToText(type, subs) {
    if (type === 'MX') return subs.map(x => x.priority + ' ' + x.server).join(', ');
    if (type === 'SRV') return subs.map(x => [x.priority, x.weight, x.port, x.host].join(' ')).join(', ');
    return subs.map(x => x.value).join(', ');
  },

  // 0 is a valid MX priority, so only a blank or non-numeric value falls back to 10.
  mxPriority(v) {
    const n = parseInt(v, 10);
    return Number.isNaN(n) ? 10 : n;
  },

  dnsSubsForApi(type, subs) {
    if (type === 'MX') return subs.map(x => ({ server: x.server, priority: this.mxPriority(x.priority) }));
    if (type === 'SRV') return subs.map(x => ({ priority: parseInt(x.priority, 10) || 0, weight: parseInt(x.weight, 10) || 0, port: parseInt(x.port, 10) || 0, host: x.host || '' }));
    return subs.map(x => ({ value: x.value }));
  },

  dnsValueForApi(type, valueStr) {
    const t = String(type).toUpperCase();
    const parts = String(valueStr).split(',').map(s => s.trim()).filter(Boolean);
    if (t === 'MX') return parts.map(s => { const m = s.split(/\s+/);
      return m.length > 1 ? { server: m[1], priority: this.mxPriority(m[0]) } : { server: m[0], priority: 10 }; });
    if (t === 'SRV') return parts.map(s => { const m = s.split(/\s+/);
      return { priority: parseInt(m[0], 10) || 0, weight: parseInt(m[1], 10) || 0, port: parseInt(m[2], 10) || 0, host: m[3] || '' }; });
    if (t === 'HTTP') return String(valueStr).trim();
    return parts.map(s => ({ value: s }));
  },

  // Legacy-editor autocorrect, applied to the API-shaped value right before
  // save: hostname targets (CNAME/ANAME value, MX server, SRV host) must be
  // fully qualified, so a missing trailing "." is added; TXT values are
  // wrapped in double quotes when the user left them bare. Constellix rejects
  // (or silently mis-stores) both shapes, and nothing server-side fixes them.
  dnsNormalizeValue(type, value) {
    const t = String(type).toUpperCase();
    const fqdn = h => { h = String(h == null ? '' : h).trim(); return h && !h.endsWith('.') ? h + '.' : h; };
    if (!Array.isArray(value)) return value;
    if (t === 'CNAME' || t === 'ANAME' || t === 'NS' || t === 'PTR') return value.map(x => ({ ...x, value: fqdn(x.value) }));
    if (t === 'MX') return value.map(x => ({ ...x, server: fqdn(x.server) }));
    if (t === 'SRV') return value.map(x => ({ ...x, host: fqdn(x.host) }));
    if (t === 'TXT') return value.map(x => {
      let v = String(x.value == null ? '' : x.value).trim();
      if (!v.startsWith('"')) v = '"' + v;
      if (v.length < 2 || !v.endsWith('"')) v = v + '"';
      return { ...x, value: v };
    });
    return value;
  },

  saveDnsReal() {
    const dom = this._domain;
    if (!dom || dom.saving) return;
    dom.saving = true;
    const all = this.state.dnsRecs || [];
    // Rows struck through with Delete become DELETE calls; a new row carries
    // its own sub-values (cleaned here), and a new row left blank is dropped.
    const del = [...(this.state.dnsDel || []), ...all.filter(r => r.deleted && r.recId).map(r => r.recId)];
    const live = all.filter(r => !r.deleted).map(r => {
      if (!r.isNew) return r;
      const subs = r.subs ? this.dnsCleanSubs(r.subs) : null;
      return { ...r, name: String(r.name || '').trim() || '@', ttl: String(r.ttl || '').trim() || '3600', subs,
        value: subs ? this.dnsSubsToText(r.type, subs) : String(r.value || '').trim() };
    }).filter(r => !r.isNew || !this.dnsRowIsEmpty(r));
    // Fold duplicate name+type rows before building calls (zone import,
    // edit-renames and several new rows for one name can create them).
    const s = this.dnsGroupRecs(live, del);
    this.setState({ dnsRecs: s.recs, dnsDel: s.del, dnsEdit: 0, dnsESubs: null });
    const base = this.dnsBase(dom);
    const bodyFor = r => ({ type: r.type, name: r.name === '@' ? '' : r.name,
      value: this.dnsNormalizeValue(r.type, (r.subs && !this.DNS_SINGLE_TYPES.includes(r.type))
        ? this.dnsSubsForApi(r.type, r.subs)
        : this.dnsValueForApi(r.type, r.value)), ttl: parseInt(r.ttl, 10) || 3600 });
    const writes = () => Promise.allSettled(s.recs.map(r => {
      if (!r.recId) return this.api(base + '/records', { method: 'POST', body: bodyFor(r) });
      if (r.edited) return this.api(base + '/records/' + encodeURIComponent(r.recId), { method: 'PUT', body: bodyFor(r) });
      return null;
    }).filter(Boolean));
    // Deletes land first so a name+type re-added in the same save does not
    // collide with the record it replaces (Constellix keeps one per name+type).
    Promise.allSettled(s.del.map(id => this.api(base + '/records/' + encodeURIComponent(id), { method: 'DELETE' })))
      .then(dr => writes().then(wr => [...dr, ...wr]))
      .then(rs => {
        if (this._domain !== dom) return;
        dom.saving = false;
        const bad = rs.filter(x => x.status === 'rejected' || (x.value && x.value.code && x.value.data && x.value.data.status >= 400));
        const failed = bad.length;
        // Pass the server's reason on (a Constellix outage, or the record it
        // rejected and why); the count alone told nobody what to do next.
        const why = (bad.map(x => x.value && x.value.message).filter(Boolean)[0]) || '';
        const err = failed ? failed + ' record change' + (failed === 1 ? '' : 's') + ' failed.' + (why ? ' ' + why : '') : '';
        dom.dnsErr = err;
        // During an outage the reload fails too and replaces this message with
        // the load error, which says the same thing; keep the save error when
        // the reload succeeds.
        this.loadDnsZone(false, err);
      });
  },

  activateDnsZone() {
    const dom = this._domain;
    if (!dom) return;
    dom.dnsLoading = true; this.setState({});
    this.api('/domain/' + dom.domainId + '/activate-dns-zone', { method: 'POST', body: {} })
      .then(() => this.loadDnsZone())
      .catch(() => { if (this._domain === dom) { dom.dnsLoading = false; dom.dnsErr = 'Could not activate the DNS zone.'; this.setState({}); } });
  },

  // ── Admin zone teardown (v1 parity; each has a v1 DELETE route) ──
  // DNS zone → Constellix, forwarding → Mailgun routes, sending → Mailgun
  // sending domain. All destructive, so each confirms with the domain name.
  async deleteZone(kind) {
    const dom = this._domain;
    if (!dom) return;
    // GET /domain/{id} carries no name; fall back to the Domains list row.
    const name = (dom.info && dom.info.name) || ((this.state.domList || this.DOMAINS || []).find(x => String(x.id) === String(dom.domainId)) || {}).name || 'this domain';
    const spec = {
      dns:     { path: '/domain/' + dom.domainId + '/dns-zone',        label: 'DNS zone',
                 warn: 'Delete the DNS zone for ' + name + '? Every record is removed at Constellix and the domain stops resolving through Anchor.' },
      forward: { path: '/domain/' + dom.domainId + '/email-forwarding', label: 'Email forwarding',
                 warn: 'Delete email forwarding for ' + name + '? All aliases stop delivering immediately.' },
      sending: { path: '/domain/' + dom.domainId + '/mailgun',          label: 'Email sending',
                 warn: 'Delete the sending zone for ' + name + '? Any site using these SMTP credentials will stop sending mail.' }
    }[kind];
    if (!spec || !(await this.uiConfirm(spec.warn))) return;
    this.setState({ zoneBusy: kind });
    this.api(spec.path, { method: 'DELETE' }).then(() => {
      if (this._domain !== dom) return;
      if (this.toast) this.toast(spec.label + ' deleted.', { kind: 'success' });
      this.setState({ zoneBusy: '', fwds: [], dnsRecs: null });
      this.loadDomainDetail(dom.domainId);
    }).catch(() => {
      this.setState({ zoneBusy: '' });
      if (this.toast) this.toast('Could not delete the ' + spec.label.toLowerCase() + '.', { kind: 'error' });
    });
  },

  // Per-tab operator teardown rows. Creation already lives in each tab's
  // Activate button (activate-dns-zone / activate-forward-email /
  // mailgun/setup), so this only adds the delete half.
  zoneAdminVals(s, dom, d, details, fwdActive) {
    const isOp = (window.CC_BOOT || {}).dcRole === 'operator';
    const busy = s.zoneBusy || '';
    return {
      zoneShowDns:  isOp && !dom.noZone && !dom.dnsLoading && !this.dnsIsR53(),
      zoneShowFwd:  isOp && fwdActive,
      zoneShowSend: isOp && !!details.mailgun_id,
      zoneDnsLabel:  busy === 'dns' ? 'Deleting…' : 'Delete DNS zone',
      zoneFwdLabel:  busy === 'forward' ? 'Deleting…' : 'Delete email forwarding',
      zoneSendLabel: busy === 'sending' ? 'Deleting…' : 'Delete sending zone',
      zoneDelDns:  () => this.deleteZone('dns'),
      zoneDelFwd:  () => this.deleteZone('forward'),
      zoneDelSend: () => this.deleteZone('sending'),
      // Domain delete is the record itself (v1's deleteDomain). Cascades to
      // the linked DNS / forwarding / sending zones when they exist.
      domShowDelete: isOp,
      domDeleteLabel: busy === 'domain' ? 'Deleting…' : 'Delete domain…',
      domDelete: () => this.deleteDomain(dom.domainId, d.name, {
        dns: !dom.noZone && !dom.dnsLoading,
        forward: fwdActive,
        sending: !!details.mailgun_id
      })
    };
  },

  // DELETE /domains/{id} — removes the CaptainCore record and any linked
  // DNS zone, Mailgun forwarding (apex), and Mailgun sending zone. Does not
  // cancel a registrar registration. extras is optional: when we already
  // know which linked services exist (detail page), the confirm names them.
  async deleteDomain(id, name, extras) {
    if (!id) return;
    const bits = [];
    if (extras) {
      if (extras.dns) bits.push('the DNS zone');
      if (extras.forward) bits.push('email forwarding');
      if (extras.sending) bits.push('the Mailgun sending zone');
    }
    const cascade = bits.length
      ? 'This also deletes ' + (bits.length === 1 ? bits[0] : bits.slice(0, -1).join(', ') + ' and ' + bits[bits.length - 1]) + '.'
      : 'This also deletes the linked DNS zone, email forwarding, and Mailgun sending zone if they exist.';
    if (!(await this.uiConfirm('Delete domain ' + name + '?\n\n' + cascade + '\n\nThe registrar registration is not cancelled. This cannot be undone.'))) return;
    if (!this._hydrated) {
      this.DOMAINS = (this.DOMAINS || []).filter(d => String(d.id) !== String(id));
      this.setState(st => ({
        domList: (st.domList || []).filter(d => String(d.id) !== String(id)),
        route: 'domains', domainId: null, zoneBusy: ''
      }));
      return;
    }
    this.setState({ zoneBusy: 'domain' });
    this.api('/domains/' + id, { method: 'DELETE' }).then(res => {
      if (res && res.code) {
        this.setState({ zoneBusy: '' });
        if (this.toast) this.toast(res.message || 'Could not delete the domain.', { kind: 'error' });
        return;
      }
      this.DOMAINS = (this.DOMAINS || []).filter(d => String(d.id) !== String(id));
      this._domain = null;
      if (this.toast) this.toast((res && res.message) || ('Deleted ' + name + '.'), { kind: 'success' });
      this.setState(st => ({
        domList: st.domList ? st.domList.filter(d => String(d.id) !== String(id)) : st.domList,
        route: 'domains', domainId: null, zoneBusy: ''
      }));
    }).catch(() => {
      this.setState({ zoneBusy: '' });
      if (this.toast) this.toast('Could not delete the domain.', { kind: 'error' });
    });
  },

  exportZoneReal(name) {
    this.api('/domains/' + this._domain.domainId + '/zone').then(zone => {
      // A failed export answers with a WP_Error body; show it rather than
      // downloading the error JSON as the zone file.
      if (!zone || typeof zone !== 'string') { this.toast((zone && zone.message) || 'Could not export the DNS zone.', { kind: 'error' }); return; }
      const text = zone;
      const a = document.createElement('a');
      a.href = URL.createObjectURL(new Blob([text], { type: 'text/plain' }));
      a.download = name + '.txt';
      a.click();
      URL.revokeObjectURL(a.href);
    }).catch(() => this.toast('Could not export the DNS zone.', { kind: 'error' }));
  },

  // ── Email forwarding ─────────────────────────────────────────
  loadForwards() {
    const dom = this._domain;
    if (!dom || !dom.info || dom.fwdLoading) return;
    const details = dom.info.details || {};
    if (!details.mailgun_forwarding_id) { dom.forwards = null; this.setState({}); return; }
    dom.fwdLoading = true; dom.fwdErr = '';
    this.setState({});
    Promise.allSettled([
      this.api('/domain/' + dom.domainId + '/email-forwards'),
      this.api('/domain/' + dom.domainId + '/email-forwarding/status')
    ]).then(([f, st]) => {
      if (this._domain !== dom) return;
      dom.fwdLoading = false;
      dom.forwards = (f.status === 'fulfilled' && Array.isArray(f.value)) ? f.value : [];
      if (f.status !== 'fulfilled') dom.fwdErr = 'Could not load forwards.';
      dom.fwdStatus = st.status === 'fulfilled' ? st.value : null;
      const ok = dom.fwdStatus && dom.fwdStatus.has_mx_record;
      this.setState({ fwds: dom.forwards.map(x => ({ uid: x.id, alias: x.name || '*',
        dest: (x.recipients || []).join(', '),
        status: (x.name || '*') === '*' ? 'Catch-all' : ok ? 'Verified' : 'Pending verification' })) });
    });
  },

  // Save the row opened by startEdit. The route accepts a comma list for
  // recipients (the model splits it) and a bare alias name, so this sends
  // the fields as typed. api() resolves a WP_Error body (400/404/500) rather
  // than rejecting, so the error check is on the payload.
  saveForwardEdit() {
    const dom = this._domain;
    const s = this.state;
    if (!dom || !s.fwdEdit || s.fwdSaving) return;
    const alias = (s.fwdEA || '').trim().replace(/@.*$/, '');
    const dest = (s.fwdED || '').split(',').map(x => x.trim()).filter(Boolean);
    if (!dest.length) { if (this.toast) this.toast('Enter at least one destination address.', { kind: 'error' }); return; }
    this.setState({ fwdSaving: true });
    this.api('/domain/' + dom.domainId + '/email-forwards/' + s.fwdEdit, { method: 'PUT',
      body: { name: alias, recipients: dest } }).then(res => {
      if (this._domain !== dom) return;
      if (res && res.code) {
        this.setState({ fwdSaving: false });
        if (this.toast) this.toast(res.message || 'Could not save the forward.', { kind: 'error' });
        return;
      }
      this.setState({ fwdEdit: '', fwdEA: '', fwdED: '', fwdSaving: false });
      if (this.toast) this.toast('Forward saved.', { kind: 'success' });
      dom.fwdLoading = false; this.loadForwards();
    }).catch(() => {
      if (this._domain !== dom) return;
      this.setState({ fwdSaving: false });
      if (this.toast) this.toast('Could not save the forward.', { kind: 'error' });
    });
  },

  // v1 parity: re-ask Mailgun to check the zone, then re-render the record
  // panel from the fresh response (GET …/status?verify=true both triggers the
  // check and returns the updated sending/receiving record sets).
  verifyForwardingDns() {
    const dom = this._domain;
    if (!dom || dom.fwdVerifying) return;
    dom.fwdVerifying = true; this.setState({});
    const tid = this.toast('Checking DNS records with Mailgun…', { kind: 'loading' });
    this.api('/domain/' + dom.domainId + '/email-forwarding/status?verify=true').then(st => {
      if (this._domain !== dom) return;
      dom.fwdVerifying = false;
      dom.fwdStatus = st || null;
      const active = st && st.state === 'active';
      this.updateToast(tid, active ? 'Domain verified with Mailgun'
        : 'Checked — some records are still pending. DNS can take up to 24 hours.',
        { kind: active ? 'success' : 'info' });
      this.setState({});
    }).catch(() => {
      if (this._domain !== dom) return;
      dom.fwdVerifying = false;
      this.updateToast(tid, 'Could not reach Mailgun to verify', { kind: 'error' });
      this.setState({});
    });
  },

  // The Constellix injection lives in Domain::activate_email_forwarding(), which
  // the activate route runs — so re-running activation is how you (re)push the
  // Mailgun records into an Anchor-managed zone. Needed when the zone was
  // created AFTER forwarding was switched on, or when records were edited away.
  async injectForwardingDns() {
    const dom = this._domain;
    if (!dom) return;
    if (!(await this.uiConfirm('Add the Mailgun verification records to this domain’s Anchor DNS zone?\n\nExisting Mailgun TXT/CNAME/MX entries are updated in place.', { label: 'Add records' }))) return;
    const tid = this.toast('Adding records to the DNS zone…', { kind: 'loading' });
    this.api('/domain/' + dom.domainId + '/activate-forward-email', { method: 'POST', body: {} }).then(async res => {
      if (this._domain !== dom) return;
      if (res && res.code === 'mx_conflict') {
        this.updateToast(tid, 'Existing MX records found', { kind: 'info' });
        if (await this.uiConfirm('This domain already has MX records. Replace them with Mailgun’s forwarding MX records?', { label: 'Replace MX records', danger: true })) this.activateForwarding(true);
        return;
      }
      if (res && res.code) { this.updateToast(tid, res.message || 'Could not add the records', { kind: 'error' }); return; }
      this.updateToast(tid, 'Records added — verifying with Mailgun…', { kind: 'success' });
      this.loadDnsZone();
      this.verifyForwardingDns();
    }).catch(() => this.updateToast(tid, 'Could not add the records', { kind: 'error' }));
  },

  activateForwarding(overwrite) {
    const dom = this._domain;
    if (!dom) return;
    dom.fwdLoading = true; dom.fwdErr = '';
    this.setState({});
    this.api('/domain/' + dom.domainId + '/activate-forward-email', { method: 'POST', body: overwrite ? { overwrite_mx: true } : {} }).then(async res => {
      if (this._domain !== dom) return;
      dom.fwdLoading = false;
      if (res && res.code === 'mx_conflict') {
        this.setState({});
        if (await this.uiConfirm('This domain already has MX records. Overwrite them with Mailgun forwarding MX records?', { label: 'Overwrite MX records', danger: true })) this.activateForwarding(true);
        return;
      }
      if (res && res.code) { dom.fwdErr = res.message || 'Activation failed.'; this.setState({}); return; }
      this.loadDomainDetail(dom.domainId);
      this.setState({ domTab: 'forwarding' });
    }).catch(() => { if (this._domain === dom) { dom.fwdLoading = false; dom.fwdErr = 'Activation failed.'; this.setState({}); } });
  },

  // ── Mailgun sending ──────────────────────────────────────────
  loadMailgun() {
    const dom = this._domain;
    if (!dom || !dom.info || dom.mgLoading) return;
    const details = dom.info.details || {};
    if (!details.mailgun_id) { dom.mailgun = null; this.setState({}); return; }
    dom.mgLoading = true; dom.mgErr = '';
    this.setState({});
    this.api('/domain/' + dom.domainId + '/mailgun').then(res => {
      if (this._domain !== dom) return;
      dom.mgLoading = false;
      if (res && res.code) { dom.mgErr = res.message || 'Could not load Mailgun details.'; }
      else dom.mailgun = res;
      this.setState({});
    }).catch(() => { if (this._domain === dom) { dom.mgLoading = false; dom.mgErr = 'Could not load Mailgun details.'; this.setState({}); } });
    this.api('/domain/' + dom.domainId + '/mailgun/events').then(res => {
      if (this._domain !== dom) return;
      dom.mgEvents = (res && Array.isArray(res.items)) ? res.items : [];
      this.setState({});
    }).catch(() => {});
    this.loadMailgunUsage(dom.mgUsagePeriod);
  },

  // Sending tab re-check. A plain reload only re-reads Mailgun's last verdict,
  // so records added since would keep reading Pending; while anything is
  // pending, ask Mailgun to look again first. The verify response skips the
  // record-name cleanup GET …/mailgun does, so the panel reloads from there.
  recheckMailgun() {
    const dom = this._domain;
    const mg = dom && dom.mailgun;
    if (!mg) { this.loadMailgun(); return; }
    if (dom.mgChecking) return;
    const recs = (mg.sending_dns_records || []).concat(mg.receiving_dns_records || []);
    const pending = (mg.domain && mg.domain.state !== 'active') || recs.some(r => r.valid !== 'valid');
    if (!pending) { this.loadMailgun(); return; }
    dom.mgChecking = true;
    const done = () => { if (this._domain !== dom) return; dom.mgChecking = false; this.loadMailgun(); };
    this.api('/domain/' + dom.domainId + '/mailgun/verify', { method: 'POST', body: {} }).then(done, done);
  },

  loadMailgunUsage(period) {
    const dom = this._domain;
    if (!dom || !dom.info) return;
    if (!(dom.info.details || {}).mailgun_id) { dom.mgUsage = null; this.setState({}); return; }
    dom.mgUsagePeriod = period; dom.mgUsageLoading = true; dom.mgUsageErr = '';
    this.setState({});
    this.api('/domain/' + dom.domainId + '/mailgun/usage?period=' + period).then(res => {
      if (this._domain !== dom || dom.mgUsagePeriod !== period) return;
      dom.mgUsageLoading = false;
      if (!res || res.code) { dom.mgUsageErr = (res && res.message) || 'Could not load usage.'; dom.mgUsage = null; }
      else dom.mgUsage = res;
      this.setState({});
    }).catch(() => { if (this._domain === dom) { dom.mgUsageLoading = false; dom.mgUsageErr = 'Could not load usage.'; this.setState({}); } });
  },

  // ── Mailgun suppressions (v1 parity: core.php View Suppressions) ──
  loadMailgunSuppressions(type) {
    const dom = this._domain;
    if (!dom) return;
    dom.suppType = type; dom.suppLoading = true; dom.suppErr = ''; dom.suppItems = null;
    this.setState({});
    this.api('/domain/' + dom.domainId + '/mailgun/suppressions/' + type).then(res => {
      if (this._domain !== dom || dom.suppType !== type) return;
      dom.suppLoading = false;
      if (!res || res.code) { dom.suppErr = (res && res.message) || 'Could not load suppressions.'; this.setState({}); return; }
      // Bounces/unsubscribes/complaints stamp created_at; the allowlist uses createdAt.
      dom.suppItems = (res.items || []).slice().sort((a, b) =>
        new Date(b.created_at || b.createdAt) - new Date(a.created_at || a.createdAt));
      this.setState({});
    }).catch(() => { if (this._domain === dom) { dom.suppLoading = false; dom.suppErr = 'Could not load suppressions.'; this.setState({}); } });
  },

  // Email log viewer ("View all logs →"). Mailgun returns newest first, 100 a
  // page; `next` is Mailgun's own paging URL (the events route re-checks it is
  // this zone's feed) and an empty page means the end of the retention window.
  // The log viewer reads whichever source opened it last: a domain's Mailgun
  // zone (/domain/{id}/mailgun) or a site environment's sending zone
  // (/sites/{id}/{env}/email-logs, gated by domain access server side).
  // A holder keeps its own items, filter, selection and paging.
  mgLogStart(h, base, host, what) {
    if (h.logBase !== base) { h.logItems = []; h.logNext = ''; h.logDone = false; h.logFilter = ''; }
    h.logBase = base; h.logHost = host; h.logWhat = what;
    h.logSel = null; h.logMsg = null;
    this._mgLog = h;
    return h;
  },

  mgLogStartDomain(dom) {
    const details = (dom.info && dom.info.details) || {};
    return this.mgLogStart(dom, '/domain/' + dom.domainId + '/mailgun', details.mailgun_zone || '', 'this domain');
  },

  loadMailgunLog(filter, more) {
    const dom = this._mgLog;
    if (!dom || (more && (dom.logLoading || dom.logDone || !dom.logNext))) return;
    if (!more) {
      dom.logFilter = filter || '';
      dom.logItems = []; dom.logNext = ''; dom.logDone = false;
    }
    const f = dom.logFilter;
    dom.logLoading = true; dom.logErr = '';
    this.setState({});
    const q = more ? 'page_url=' + encodeURIComponent(dom.logNext)
      : 'limit=100' + (f ? '&event=' + encodeURIComponent(f) : '');
    this.api(dom.logBase + '/events?' + q).then(res => {
      if (this._mgLog !== dom || dom.logFilter !== f) return;
      dom.logLoading = false;
      if (!res || res.code || !Array.isArray(res.items)) {
        dom.logErr = (res && res.message) || 'Could not load the email log.';
        this.setState({}); return;
      }
      dom.logItems = dom.logItems.concat(res.items);
      dom.logNext = (res.paging && res.paging.next) || '';
      // A short page is the last one (Mailgun still hands back a next URL).
      dom.logDone = res.items.length < 100 || !dom.logNext;
      this.setState({});
    }).catch(() => { if (this._mgLog === dom) { dom.logLoading = false; dom.logErr = 'Could not load the email log.'; this.setState({}); } });
  },

  // Opens one event. Its whole message history (accepted → retries →
  // delivered/failed) comes from Mailgun by message-id, since the loaded page
  // may be filtered or cut off mid-history.
  openMailgunLogEvent(ev) {
    const dom = this._mgLog;
    if (!dom || !ev) return;
    const mid = ev.message && ev.message.headers && ev.message.headers['message-id'];
    dom.logSel = ev; dom.logTrail = null; dom.logMsg = null;
    this.setState({ mgLogRaw: false, mgLogMsgTab: '' });
    if (!mid) return;
    this.api(dom.logBase + '/events?limit=50&message-id=' + encodeURIComponent(mid)).then(res => {
      if (this._mgLog !== dom || dom.logSel !== ev) return;
      dom.logTrail = (res && Array.isArray(res.items)) ? res.items : [];
      this.setState({});
    }).catch(() => { if (this._mgLog === dom && dom.logSel === ev) { dom.logTrail = []; this.setState({}); } });
  },

  // The stored copy of the message (body, headers, attachment names). Mailgun
  // keeps these for a few days; past that the route answers message_expired.
  loadMailgunStoredMessage(ev) {
    const dom = this._mgLog;
    const url = ev && ev.storage && ev.storage.url;
    if (!dom || !url) return;
    dom.logMsg = { loading: true, err: '', data: null };
    this.setState({});
    this.api(dom.logBase + '/message?url=' + encodeURIComponent(url)).then(res => {
      if (this._mgLog !== dom || dom.logSel !== ev) return;
      if (!res || res.code) dom.logMsg = { loading: false, err: (res && res.message) || 'Could not load the message.', data: null };
      else dom.logMsg = { loading: false, err: '', data: res };
      this.setState({ mgLogMsgTab: res && res.html ? 'html' : 'text' });
    }).catch(() => { if (this._mgLog === dom && dom.logSel === ev) { dom.logMsg = { loading: false, err: 'Could not load the message.', data: null }; this.setState({}); } });
  },

  async deleteMailgunSuppression(item) {
    const dom = this._domain;
    if (!dom) return;
    const type = dom.suppType || 'bounces';
    const identifier = type === 'whitelists' ? item.value : item.address;
    if (!identifier || !(await this.uiConfirm('Remove ' + identifier + ' from the ' + (type === 'whitelists' ? 'allowlist' : type) + '?'))) return;
    dom.suppLoading = true;
    this.setState({});
    this.api('/domain/' + dom.domainId + '/mailgun/suppressions/' + type + '?address=' + encodeURIComponent(identifier), { method: 'DELETE' })
      .then(() => { if (this._domain !== dom) return;
        if (this.toast) this.toast(identifier + ' removed.', { kind: 'success' });
        dom.suppLoading = false;
        this.loadMailgunSuppressions(type); })
      .catch(() => { if (this._domain === dom) { dom.suppLoading = false; this.setState({});
        if (this.toast) this.toast('Could not remove ' + identifier + '.', { kind: 'error' }); } });
  },

  // Deploy the zone's SMTP credentials to a connected site via Gravity SMTP.
  // The v1 endpoint only reads site_id / environment / from_name; an empty
  // from_name keeps the site's current one.
  deployMailgunReal() {
    const dom = this._domain;
    const site = this.state.mgDepTarget;
    const from = (this.state.mgDepFrom || '').trim();
    if (!dom || !site || this.state.mgDepBusy) return;
    this.setState({ mgDepBusy: true });
    this.api('/domain/' + dom.domainId + '/mailgun/deploy', { method: 'POST',
      body: { site_id: site.id, environment: site.environment, from_name: from } }).then(res => {
      if (res && res.code) { this.setState({ mgDepBusy: false });
        if (this.toast) this.toast(res.message || 'Mailgun deploy failed.', { kind: 'error' }); return; }
      this.setState({ mgDepBusy: false, mgDeployOpen: false });
      if (this.toast) this.toast('Gravity SMTP deployed to ' + site.name + ' (' + site.environment + ').', { kind: 'success' });
    }).catch(() => { this.setState({ mgDepBusy: false });
      if (this.toast) this.toast('Mailgun deploy failed.', { kind: 'error' }); });
  },

  // Rotate the zone's SMTP password at Mailgun, then push only the new
  // password to the picked sites (POST /domain/{id}/mailgun/rotate). The old
  // password stops working at once, so the dialog stays open on the results
  // and Retry resends the stored password (rotate:false) to the same sites.
  async rotateMailgunReal(retry) {
    const dom = this._domain;
    const s = this.state;
    if (!dom || s.mgRotBusy) return;
    const sel = s.mgRotSel || {};
    const targets = retry ? (s.mgRotTargets || [])
      : ((dom.info && dom.info.connected_sites) || []).filter(cs => sel[cs.id + '|' + cs.environment])
        .map(cs => ({ site_id: cs.id, environment: cs.environment }));
    if (!retry && !targets.length && !(await this.uiConfirm('Rotate without deploying? The current password stops working right away and no site gets the new one.', { label: 'Rotate only', danger: true }))) return;
    this.setState({ mgRotBusy: true, mgRotTargets: targets });
    this.api('/domain/' + dom.domainId + '/mailgun/rotate', { method: 'POST',
      body: { targets, rotate: !retry } }).then(res => {
      if (this._domain !== dom) return;
      if (!res || res.code) { this.setState({ mgRotBusy: false });
        if (this.toast) this.toast((res && res.message) || 'Could not rotate the password.', { kind: 'error' }); return; }
      this.setState({ mgRotBusy: false, mgRotResults: res.results || [], mgRotDone: true });
      if (this.toast) this.toast(res.success
        ? (retry ? 'Password redeployed.' : 'Password rotated' + (targets.length ? ' and deployed.' : '.'))
        : 'Password ' + (retry ? 'redeploy' : 'rotated, but a deploy') + ' failed.', { kind: res.success ? 'success' : 'error' });
    }).catch(() => { if (this._domain === dom) { this.setState({ mgRotBusy: false });
      if (this.toast) this.toast('Could not rotate the password.', { kind: 'error' }); } });
  },

  // Sync a domain's full account list (v1's updateDomainAccount):
  // PUT /domains/{id}/account { account_ids, provider_id }. assign_accounts()
  // diffs against the pivot table, so the FULL desired list goes up each
  // time. provider_id must ride along with its current value — the endpoint
  // writes it unconditionally and omitting it would clear the registrar link.
  saveDomainAccounts(ids, label) {
    const dom = this._domain;
    if (!dom) return;
    const tid = this.toast('Saving account assignment…', { kind: 'loading' });
    this.api('/domains/' + dom.domainId + '/account', { method: 'PUT',
      body: { account_ids: ids, provider_id: this.domainProviderId(dom) } }).then(res => {
      if (res && (res.errors || res.code)) { this.updateToast(tid, 'Could not save the assignment', { kind: 'error' }); return; }
      this.updateToast(tid, label, { kind: 'success' });
      this.setState({ dmaOpen: false });
      this.loadDomainDetail(dom.domainId);
    }).catch(() => this.updateToast(tid, 'Could not save the assignment', { kind: 'error' }));
  },

  // The domain's current registrar provider id: the loaded detail
  // (GET /domain/{id} returns provider_id) first, else the list row.
  domainProviderId(dom) {
    if (dom.info && dom.info.provider_id != null && dom.info.provider_id !== '') return String(dom.info.provider_id);
    const row = (this.state.domList || this.DOMAINS).find(x => x.id === String(dom.domainId)) || {};
    return row.providerId ? String(row.providerId) : null;
  },

  // Registrar providers for the Edit registrar picker (legacy Edit Domain's
  // Provider autocomplete, which listed hoverdotcom + spaceship connections).
  // GET /providers is operator-only; fetched once per session.
  REGISTRAR_KINDS: ['hoverdotcom', 'spaceship'],
  loadRegistrarProviders() {
    if (this._regProviders !== undefined) return;
    this._regProviders = null; // loading
    this.api('/providers').then(list => {
      this._regProviders = (Array.isArray(list) ? list : []).filter(p => this.REGISTRAR_KINDS.includes(p.provider));
      this.setState({});
    }).catch(() => { this._regProviders = []; this.setState({}); });
  },

  // Set (or clear) where the domain is registered. Same endpoint as the
  // account assignment — it writes both fields unconditionally, so the
  // current account list rides along unchanged. providerId null = external.
  saveDomainRegistrar(providerId, label) {
    const dom = this._domain;
    if (!dom) return;
    const ids = ((dom.info && dom.info.accounts) || []).filter(a => a && a.account_id).map(a => String(a.account_id));
    const tid = this.toast('Saving registrar…', { kind: 'loading' });
    this.api('/domains/' + dom.domainId + '/account', { method: 'PUT',
      body: { account_ids: ids, provider_id: providerId } }).then(res => {
      if (res && (res.errors || res.code)) { this.updateToast(tid, 'Could not save the registrar', { kind: 'error' }); return; }
      this.updateToast(tid, label, { kind: 'success' });
      // Keep the Domains list column in step (same mapping as data.js hydrate).
      const prov = providerId ? (this._regProviders || []).find(p => String(p.provider_id) === String(providerId)) : null;
      const isOp = ((window.CC_BOOT && window.CC_BOOT.dcRole) || 'operator') === 'operator';
      const brand = (window.CC_BOOT && window.CC_BOOT.name) || 'Anchor Hosting';
      const registrar = providerId ? (isOp && prov ? prov.name : brand) : 'External';
      const patch = r => String(r.id) === String(dom.domainId) ? { ...r, providerId: providerId || '', registrar } : r;
      this.DOMAINS = (this.DOMAINS || []).map(patch);
      this.setState(st => ({ drgOpen: false, domList: st.domList ? st.domList.map(patch) : st.domList }));
      this.loadDomainDetail(dom.domainId);
    }).catch(() => this.updateToast(tid, 'Could not save the registrar', { kind: 'error' }));
  },

  // ── Binding overrides (spread at the end of computeDomain) ───
  // Shared by the domain Sending tab and the site page email log.
  mgLogHelpers() {
    const evWhen = (ev, full) => {
      if (!ev || !ev.timestamp) return '';
      const dt = new Date(ev.timestamp * 1000);
      if (full) return dt.toLocaleString([], { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', second: '2-digit', timeZoneName: 'short' });
      const time = dt.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
      return dt.toDateString() === new Date().toDateString() ? time
        : dt.toLocaleDateString([], { month: 'short', day: 'numeric' }) + ' ' + time;
    };
    const evHdr = ev => (ev && ev.message && ev.message.headers) || {};
    const evDs = ev => (ev && ev['delivery-status']) || {};
    const evTemp = ev => ev && ev.event === 'failed' && ev.severity === 'temporary';
    const evBadge = ev => {
      const e = (ev && ev.event) || '';
      const label = evTemp(ev) ? 'retrying' : e === 'complained' ? 'spam report' : (e || 'event');
      const tone = e === 'delivered' ? 'ok' : (evTemp(ev) || e === 'complained') ? 'warn'
        : (e === 'failed' || e === 'rejected') ? 'bad' : (e === 'accepted' || e === 'stored') ? '' : 'brand';
      return { label, fg: tone ? 'var(--' + (tone === 'brand' ? 'brand-ink' : tone) + ')' : 'var(--ink-dim)',
        bg: tone ? 'var(--' + tone + '-soft)' : 'var(--panel-2)' };
    };
    const reasonText = {
      'suppress-bounce': 'Not sent. This address is on the bounce list from an earlier hard bounce, so Mailgun skips it. Remove it under Suppressions to send to it again.',
      'suppress-unsubscribe': 'Not sent. The recipient unsubscribed from this domain’s mail.',
      'suppress-complaint': 'Not sent. The recipient reported earlier mail from this domain as spam.',
      'old': 'Mailgun kept retrying and gave up once the message was too old to deliver.',
      'espblock': 'The recipient’s email provider blocked the message.',
      'hardfail': 'The recipient address is not valid.'
    };
    const evSummary = ev => {
      const ds = evDs(ev), e = ev && ev.event;
      const smtp = [ds.code, ds['enhanced-code']].filter(Boolean).join(' ');
      if (e === 'delivered') return 'Delivered' + (ds['mx-host'] ? ' to ' + ds['mx-host'] : '') + (ds['session-seconds'] ? ' in ' + ds['session-seconds'] + 's' : '') + '. The receiving server accepted it' + (smtp ? ' with ' + smtp : '') + '.';
      if (e === 'accepted') return 'Mailgun accepted the message from the sending site and queued it for delivery.';
      if (e === 'rejected') return 'Mailgun refused the message before sending it' + ((ev.reject && ev.reject.reason) ? ': ' + ev.reject.reason : '.');
      if (e === 'complained') return 'The recipient marked this message as spam. Mailgun adds them to the complaints list and will not send to them again.';
      if (e === 'failed') {
        if (reasonText[ev.reason]) return reasonText[ev.reason];
        if (evTemp(ev)) return 'Temporary failure on attempt ' + (ds['attempt-no'] || 1) + '. Mailgun will retry automatically.';
        return 'Permanent failure, so Mailgun will not retry. The SMTP response below is what the receiving side reported.';
      }
      if (e === 'opened') return 'The recipient opened the message.';
      if (e === 'clicked') return 'The recipient clicked a link' + (ev.url ? ': ' + ev.url : '.');
      if (e === 'unsubscribed') return 'The recipient unsubscribed.';
      return '';
    };
    const evText = ev => (evHdr(ev).subject || '(no subject)') + (ev.recipient ? ' → ' + ev.recipient : '');
    return { evWhen, evHdr, evDs, evTemp, evBadge, evSummary, evText };
  },

  // Values for the email log dialog, from the active holder (this._mgLog).
  mgLogVals() {
    const dom = this._mgLog, s = this.state;
    if (!dom) return { mgLogOpen: false };
    const { evWhen, evHdr, evDs, evBadge, evSummary } = this.mgLogHelpers();
    const logQ = (s.mgLogQ || '').trim().toLowerCase();
    const logRows = (dom.logItems || [])
      .filter(ev => !logQ || [evHdr(ev).subject, evHdr(ev).from, ev.recipient, ev.event, evDs(ev).message, ev.reason]
        .filter(Boolean).join(' ').toLowerCase().includes(logQ))
      .map(ev => { const b = evBadge(ev);
        return { when: evWhen(ev), badge: b.label, badgeFg: b.fg, badgeBg: b.bg,
          subject: evHdr(ev).subject || '(no subject)', to: ev.recipient || '',
          open: () => this.openMailgunLogEvent(ev) }; });
    const logFilters = [['', 'All'], ['delivered', 'Delivered'], ['failed', 'Failed'], ['accepted', 'Accepted'], ['rejected', 'Rejected'], ['complained', 'Spam reports']]
      .map(([id, label]) => ({ label,
        fg: (dom.logFilter || '') === id ? 'var(--ink)' : 'var(--ink-dim)',
        bg: (dom.logFilter || '') === id ? 'var(--panel-2)' : 'transparent',
        go: () => { dom.logSel = null; this.loadMailgunLog(id); } }));
    const logNote = dom.logErr ? dom.logErr
      : (!dom.logLoading && dom.logItems && !dom.logItems.length) ? 'No ' + (dom.logFilter ? dom.logFilter + ' ' : '') + 'events in Mailgun’s log for ' + (dom.logWhat || 'this domain') + '.'
      : (logQ && !logRows.length && (dom.logItems || []).length) ? 'No loaded events match “' + s.mgLogQ.trim() + '”.' : '';
    const sel = dom.logSel;
    const selDs = evDs(sel), selHdr = evHdr(sel), selBadge = evBadge(sel);
    const selEnv = (sel && sel.envelope) || {}, selMsg = (sel && sel.message) || {}, selFlags = (sel && sel.flags) || {};
    const yn = v => v === true ? 'yes' : v === false ? 'no' : '';
    const logFields = sel ? [
      ['When', evWhen(sel, true)],
      ['From', selHdr.from || selEnv.sender],
      ['To', sel.recipient || selHdr.to],
      ['Subject', selHdr.subject],
      ['SMTP response', [[selDs.code, selDs['enhanced-code']].filter(Boolean).join(' '), selDs.message].filter(Boolean).join(' · '), true],
      ['Details', selDs.description],
      ['Reason', [sel.severity, sel.reason, selDs['bounce-type'] ? selDs['bounce-type'] + ' bounce' : ''].filter(Boolean).join(' · ')],
      ['Receiving server', [selDs['mx-host'], selDs['mx-host-ip'] ? '(' + selDs['mx-host-ip'] + ')' : ''].filter(Boolean).join(' '), true],
      ['Encryption', selDs.tls !== undefined ? 'TLS ' + yn(selDs.tls) + (selDs['certificate-verified'] !== undefined ? ' · certificate verified ' + yn(selDs['certificate-verified']) : '') : ''],
      ['Recipient provider', sel['recipient-provider']],
      ['Attempt', selDs['attempt-no'] ? String(selDs['attempt-no']) + (selDs['session-seconds'] ? ' · ' + selDs['session-seconds'] + 's session' : '') : ''],
      ['Sending IP', selEnv['sending-ip'], true],
      ['Signed with', sel['primary-dkim'], true],
      ['Size', selMsg.size ? (selMsg.size >= 1048576 ? (selMsg.size / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(selMsg.size / 1024)) + ' KB') : ''],
      ['Attachments', (selMsg.attachments || []).map(a => a.filename || a.name).filter(Boolean).join(', ')],
      ['Tags', (sel.tags || []).join(', ')],
      ['Test mode', selFlags['is-test-mode'] ? 'yes, Mailgun did not really send it' : ''],
      ['Message ID', selHdr['message-id'], true],
      ['Event ID', sel.id, true]
    ].filter(f => f[1]).map(([k, v, mono]) => ({ k, v: String(v), font: mono ? '400 var(--fs-12)/1.5 var(--mono)' : '400 var(--fs-13)/1.5 var(--sans)' })) : [];
    const logTrail = (dom.logTrail || []).slice().sort((a, b) => a.timestamp - b.timestamp).map(t => { const b = evBadge(t), ds = evDs(t);
      return { when: new Date(t.timestamp * 1000).toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', second: '2-digit' }),
        badge: b.label, badgeFg: b.fg, badgeBg: b.bg,
        line: [t.recipient, ds.message || (ds['mx-host'] ? 'via ' + ds['mx-host'] : '')].filter(Boolean).join(' · '),
        rowBg: sel && t.id === sel.id ? 'var(--panel-2)' : 'transparent',
        open: () => { dom.logSel = t; dom.logMsg = null; this.setState({ mgLogRaw: false }); } }; });
    const lm = dom.logMsg, lmd = lm && lm.data;
    const msgTab = s.mgLogMsgTab || (lmd && lmd.html ? 'html' : 'text');
    const logMsgTabs = lmd ? [['html', 'HTML', !!lmd.html], ['text', 'Plain text', !!lmd.text], ['headers', 'Headers', true]]
      .filter(t => t[2]).map(([id, label]) => ({ label,
        fg: msgTab === id ? 'var(--ink)' : 'var(--ink-dim)', bg: msgTab === id ? 'var(--panel-2)' : 'transparent',
        go: () => this.setState({ mgLogMsgTab: id }) })) : [];
    return {
      mgLogHost: dom.logHost || '',
      closeMgLog: () => this.setState({ mgLogOpen: false }),
      mgLogOpen: !!s.mgLogOpen,
      mgLogList: !sel, mgLogDetail: !!sel,
      mgLogQ: s.mgLogQ || '', onMgLogQ: e => this.setState({ mgLogQ: e.target.value }),
      mgLogFilters: logFilters,
      mgLogRefresh: () => { if (sel) this.openMailgunLogEvent(sel); else this.loadMailgunLog(dom.logFilter || ''); },
      mgLogRows: logRows, mgLogHasRows: logRows.length > 0,
      mgLogNotice: !!logNote, mgLogNoticeText: logNote,
      mgLogLoading: !!dom.logLoading,
      mgLogCanMore: !dom.logLoading && !dom.logDone && !!dom.logNext && !logQ,
      mgLogMore: () => this.loadMailgunLog(dom.logFilter, true),
      mgLogCount: (dom.logItems || []).length ? (logQ ? logRows.length + ' of ' : '') + dom.logItems.length + ' events loaded' + (dom.logDone ? ', end of Mailgun’s log' : '') : '',
      mgLogBack: () => { dom.logSel = null; dom.logMsg = null; this.setState({}); },
      mgLogSelBadge: selBadge.label, mgLogSelFg: selBadge.fg, mgLogSelBg: selBadge.bg,
      mgLogSelSubject: sel ? (selHdr.subject || '(no subject)') : '',
      mgLogSelSummary: sel ? evSummary(sel) : '',
      mgLogFields: logFields,
      mgLogTrail: logTrail, mgLogHasTrail: logTrail.length > 1,
      mgLogTrailLoading: !!sel && dom.logTrail === null && !!selHdr['message-id'],
      mgLogCanMsg: !!(sel && sel.storage && sel.storage.url) && !lm,
      mgLogLoadMsg: () => this.loadMailgunStoredMessage(sel),
      mgLogMsgNotice: !!(lm && (lm.loading || lm.err)), mgLogMsgNoticeText: lm ? (lm.loading ? 'Loading the stored message…' : lm.err) : '',
      mgLogHasMsg: !!lmd, mgLogMsgTabs: logMsgTabs,
      mgLogMsgHtml: !!lmd && msgTab === 'html', mgLogMsgText: !!lmd && msgTab === 'text', mgLogMsgHeaders: !!lmd && msgTab === 'headers',
      mgLogMsgHtmlDoc: lmd ? lmd.html : '', mgLogMsgPlain: lmd ? lmd.text : '',
      mgLogMsgHeaderRows: lmd ? (lmd.headers || []).map(([k, v]) => ({ k, v })) : [],
      mgLogMsgFiles: lmd && (lmd.attachments || []).length ? 'Attachments: ' + lmd.attachments.map(a => a.name + (a.size ? ' (' + Math.max(1, Math.round(a.size / 1024)) + ' KB)' : '')).join(', ') : '',
      mgLogRaw: !!s.mgLogRaw, mgLogRawLabel: s.mgLogRaw ? 'Hide raw event' : 'Raw event',
      mgLogToggleRaw: () => this.setState({ mgLogRaw: !s.mgLogRaw }),
      mgLogRawText: sel && s.mgLogRaw ? JSON.stringify(sel, null, 2) : ''
    };
  },

  realDomainVals(s, d) {
    const dom = (this._domain && this._domain.domainId === s.domainId) ? this._domain : null;
    if (!dom) return {};
    const info = dom.info || {};
    const provider = (info.provider && !info.provider.errors) ? info.provider : null;
    const details = info.details || {};
    const dnsNote = dom.dnsLoading ? 'Loading DNS records…'
      : dom.saving ? 'Saving record changes…'
      : dom.noZone ? 'No DNS zone is active for this domain.'
      : dom.noReplica ? 'This zone has not been copied to Route 53 yet.'
      : dom.dnsErr || '';
    const lazyTabs = [['dns', 'DNS'], ['registrar', 'Registrar'], ['forwarding', 'Email forwarding'], ['sending', 'Sending']].map(([id, label]) => ({ label,
      fg: s.domTab === id ? 'var(--brand-ink)' : 'var(--ink-dim)',
      line: s.domTab === id ? 'var(--brand)' : 'transparent',
      go: () => { this.setState({ domTab: id }); this.refreshDomainTab(id); } }));
    const owner = (provider && provider.contacts && (provider.contacts.owner || provider.contacts.admin)) || {};
    const ct = {
      Name: owner.name || [owner.firstName, owner.lastName].filter(Boolean).join(' ') || '—',
      Organization: owner.organization || owner.org_name || '—',
      Email: owner.email || '—',
      Phone: owner.phone || '—',
      Address: owner.address1 || owner.address || '—',
      'City / State': [owner.city, owner.stateProvince || owner.state].filter(Boolean).join(', ') || '—',
      Country: owner.country || '—'
    };
    const nsReal = (provider && Array.isArray(provider.nameservers) && provider.nameservers.length)
      ? provider.nameservers.map(n => (n && n.value) || String(n)).filter(Boolean)
      : (dom.dns && Array.isArray(dom.dns.nameservers) ? dom.dns.nameservers.map(n => (n && n.value) || String(n)) : []);
    const regToggle = (key, label, path) => ({ label,
      bg: s.reg[key] ? 'var(--brand)' : 'var(--rule)',
      just: s.reg[key] ? 'flex-end' : 'flex-start',
      state: provider ? (s.reg[key] ? 'On' : 'Off') : '—',
      flip: () => { if (!provider) return;
        const next = !this.state.reg[key];
        this.setState(st => ({ reg: { ...st.reg, [key]: next } }));
        this.api('/domain/' + dom.domainId + '/' + path + '_' + (next ? 'on' : 'off')).catch(() => {}); } });
    const fwdActive = !!details.mailgun_forwarding_id;
    const mgActive = !!details.mailgun_id;
    // Mailgun splits what it needs into sending records (SPF/DKIM/CNAME) and
    // receiving records (the two MX rows). Both have to land in DNS before the
    // zone verifies, so show them in one table — MX carries a priority, which
    // rides in the value column the way a zone file writes it.
    const mgRec = (r, withPriority) => ({
      type: String(r.record_type || '').toUpperCase(), host: r.name || '',
      value: (withPriority && r.priority != null && r.priority !== '' ? r.priority + ' ' : '') + (r.value || ''),
      stLabel: r.valid === 'valid' ? 'Verified' : 'Pending', stFg: r.valid === 'valid' ? 'var(--ok)' : 'var(--warn)',
      pending: r.valid !== 'valid',
      verify: () => { this.api('/domain/' + dom.domainId + '/mailgun/verify', { method: 'POST', body: {} })
        .then(() => { dom.mgLoading = false; dom.mailgun = null; this.loadMailgun(); }).catch(() => {}); } });
    const mgRecs = ((dom.mailgun && dom.mailgun.sending_dns_records) || []).map(r => mgRec(r, false))
      .concat(((dom.mailgun && dom.mailgun.receiving_dns_records) || []).map(r => mgRec(r, true)));
    const usage = dom.mgUsage;
    const usageSeries = (usage && usage.series) || [];
    const usagePeak = usageSeries.reduce((m, b) => Math.max(m, b.sent), 0) || 1;
    const usageTotals = (usage && usage.totals) || {};
    const num = n => (n == null ? '—' : Number(n).toLocaleString());
    const mgUsagePeriods = [['day', 'Daily'], ['month', 'Monthly'], ['year', 'Yearly']].map(([id, label]) => ({ label,
      fg: dom.mgUsagePeriod === id ? 'var(--ink)' : 'var(--ink-dim)',
      bg: dom.mgUsagePeriod === id ? 'var(--panel-2)' : 'transparent',
      go: () => this.loadMailgunUsage(id) }));
    const mgUsageStats = [
      { label: 'Sent', v: num(usageTotals.sent), fg: 'var(--ink)' },
      { label: 'Delivered', v: num(usageTotals.delivered), fg: 'var(--ok)' },
      { label: 'Failed', v: num(usageTotals.failed), fg: 'var(--bad)' },
      { label: 'Delivery rate', v: usageTotals.delivery_rate == null ? '—' : usageTotals.delivery_rate + '%', fg: 'var(--ink)' }
    ];
    // Every Nth label only — a label is wider than one of 30 daily bar slots, so the
    // rest are blanked and the kept ones are allowed to overflow into their neighbors.
    const usageSkip = Math.ceil(usageSeries.length / 6) || 1;
    const mgUsageBars = usageSeries.map((b, i) => ({
      h: Math.max(2, Math.round(b.sent / usagePeak * 100)) + '%',
      tip: b.label + ' · ' + b.sent + ' sent, ' + b.delivered + ' delivered, ' + b.failed + ' failed',
      label: i % usageSkip === 0 ? b.label : '',
      // Hover tooltip, same pattern as the site Stats chart (stats.js).
      bucket: b.label, sent: String(b.sent), delivered: String(b.delivered), failed: String(b.failed),
      // Snap to the column, not the cursor — shared helper with the Stats chart.
      enter: (e) => this.setState(this.barAnchor(e, 'mgHover', i)) }));
    const mgHi = s.mgHoverIdx;
    const mgHovered = (mgHi != null && mgHi >= 0 && mgHi < mgUsageBars.length) ? mgUsageBars[mgHi] : null;
    const suppType = dom.suppType || 'bounces';
    const suppRows = (dom.suppItems || []).map(item => ({
      addr: suppType === 'whitelists' ? (item.value || '') : (item.address || ''),
      detail: suppType === 'bounces' ? [item.code, item.error].filter(Boolean).join(' · ')
        : suppType === 'unsubscribes' ? (Array.isArray(item.tags) ? item.tags.filter(t => t && t !== '*').join(', ') : '')
        : suppType === 'whitelists' ? (item.reason || '') : '',
      date: (dt => isNaN(dt) ? '' : dt.toLocaleDateString([], { month: 'short', day: 'numeric', year: 'numeric' }))(new Date(item.created_at || item.createdAt)),
      del: () => this.deleteMailgunSuppression(item) }));
    const suppNote = dom.suppLoading ? 'Loading suppressions…'
      : dom.suppErr ? dom.suppErr
      : (dom.suppItems && !dom.suppItems.length ? 'No entries on the ' + (suppType === 'whitelists' ? 'allowlist' : suppType) + ' list.' : '');
    const depQ = (s.mgDepQ || '').toLowerCase();
    const depRows = (info.connected_sites || [])
      .filter(cs => !depQ || (cs.name + ' ' + cs.environment).toLowerCase().includes(depQ))
      .map(cs => ({ name: cs.name, env: cs.environment, pick: () => this.setState({ mgDepTarget: cs }) }));
    const rotSel = s.mgRotSel || {};
    const rotRows = (info.connected_sites || []).map(cs => {
      const key = cs.id + '|' + cs.environment, on = !!rotSel[key];
      return { name: cs.name, env: cs.environment, check: on ? '✓' : '', checkBg: on ? 'var(--brand)' : 'var(--paper)',
        toggle: () => this.setState({ mgRotSel: Object.assign({}, rotSel, { [key]: !on }) }) };
    });
    const rotResults = (s.mgRotResults || []).map(r => ({ site: r.site,
      status: r.success ? (r.updated + ' updated') : (r.message || 'Failed'),
      fg: r.success ? 'var(--ok)' : 'var(--bad)' }));
    // ── Email log (Mailgun events) ──
    const { evWhen, evText } = this.mgLogHelpers();
    const mgEvents = (dom.mgEvents || []).map(ev => ({
      t: evWhen(ev),
      text: (ev.event || '') + ' · ' + evText(ev),
      open: () => { this.mgLogStartDomain(dom); this.setState({ mgLogOpen: true, mgLogQ: '' }); this.loadMailgunLog(''); this.openMailgunLogEvent(ev); } }));
    const accs = (info.accounts || []).filter(a => a && (a.account_id || a.name));
    // Operator-only account assignment (legacy Edit Domain parity): the ✕ on
    // a chip unassigns, the Assign… link opens a searchable account picker.
    const isOpDom = ((window.CC_BOOT && window.CC_BOOT.dcRole) || 'operator') === 'operator';
    const accIds = accs.map(a => String(a.account_id));
    const dmaQ = (s.dmaQ || '').toLowerCase();
    const dmaRows = (s.dmaOpen ? this.ACCOUNTS : [])
      .filter(a => !accIds.includes(String(a.id)))
      .filter(a => !dmaQ || (a.name || '').toLowerCase().includes(dmaQ))
      .slice(0, 100)
      .map(a => ({
        label: a.name,
        sub: [a.sites + ' site' + (a.sites === 1 ? '' : 's'), a.plan].filter(Boolean).join(' · '),
        pick: () => this.saveDomainAccounts([...accIds, String(a.id)], 'Assigned ' + a.name)
      }));
    // Registrar row: the connection's name (Hover.com / Spaceship) for
    // operators, the brand for customers, "External" when unlinked. The
    // provider_id link is what says "registered through us"; the remote
    // lookup may still be loading or erroring, so it is only decoration.
    const curProviderId = this.domainProviderId(dom);
    const listRow = (s.domList || this.DOMAINS || []).find(x => String(x.id) === String(dom.domainId)) || {};
    const regProv = curProviderId ? (this._regProviders || []).find(p => String(p.provider_id) === curProviderId) : null;
    const regLabel = !curProviderId ? 'External'
      : (regProv ? regProv.name : (listRow.registrar || 'Connected')) + (provider && provider.status ? ' · ' + provider.status : '');
    const drgRows = !s.drgOpen ? [] : [
      ...(this._regProviders || []).map(p => ({
        label: p.name, sub: p.provider === 'hoverdotcom' ? 'Hover.com connection' : p.provider === 'spaceship' ? 'Spaceship connection' : p.provider,
        current: String(p.provider_id) === curProviderId, action: String(p.provider_id) === curProviderId ? 'Current' : 'Select',
        pick: () => { if (String(p.provider_id) !== curProviderId) this.saveDomainRegistrar(String(p.provider_id), 'Registered through ' + p.name); } })),
      { label: 'Registered externally', sub: 'Managed at another registrar; no Anchor registrar connection',
        current: !curProviderId, action: !curProviderId ? 'Current' : 'Select',
        pick: () => { if (curProviderId) this.saveDomainRegistrar(null, 'Marked as registered externally'); } }
    ];
    return {
      domTabs: lazyTabs,
      domStatus: (dom.noZone ? 'DNS inactive' : 'DNS active') + (curProviderId ? ' · Registered through ' + (regProv ? regProv.name : (listRow.registrar || 'Anchor Hosting')) : ' · Registered externally'),
      domHasAccounts: accs.length > 0 || isOpDom,
      domAccounts: accs.map(a => { const name = this.decodeHtml(a.name);
        return {
          name,
          open: () => this.openAccount(String(a.account_id)),
          canDrop: isOpDom,
          drop: async (e) => { e.stopPropagation();
            if (!(await this.uiConfirm('Remove ' + name + ' from this domain? Its members lose access to the domain.'))) return;
            this.saveDomainAccounts(accIds.filter(id => id !== String(a.account_id)), 'Removed ' + name); }
        }; }),
      domCanAssign: isOpDom,
      openDmaDlg: () => this.setState({ dmaOpen: true, dmaQ: '' }),
      dmaOpen: !!s.dmaOpen,
      closeDma: () => this.setState({ dmaOpen: false }),
      dmaQ: s.dmaQ || '', onDmaQ: e => this.setState({ dmaQ: e.target.value }),
      dmaRows, dmaHasRows: dmaRows.length > 0, dmaEmpty: !!s.dmaOpen && dmaRows.length === 0,
      dnsNotice: !!dnsNote, dnsNoticeText: dnsNote,
      // Provider switch, administrators only while Route 53 is in testing: the
      // live Constellix zone, or its Route 53 replica edited through the same
      // editor. Route 53 has no zone import / BIND export here, and its banner
      // says edits do not reach Constellix. The REST routes are admin-only too.
      dnsShowProv: (window.CC_BOOT || {}).role === 'administrator',
      dnsProvTabs: [['constellix', 'Constellix', 'live'], ['route53', 'Route 53', 'replica']].map(([id, label, sub]) => {
        const on = (s.dnsProv || 'constellix') === id;
        return { label, sub, fg: on ? 'var(--brand-ink)' : 'var(--ink-dim)', bg: on ? 'var(--brand-soft)' : 'transparent',
          go: () => this.dnsSwitchProv(id) }; }),
      dnsShowZoneTools: (s.dnsProv || 'constellix') !== 'route53',
      dnsR53Bar: (s.dnsProv || 'constellix') === 'route53' && !!dom.r53 && !dom.dnsLoading,
      dnsR53Text: !dom.r53 ? '' : 'Route 53 replica, not serving traffic yet. Edits here change only Route 53'
        + (dom.r53.status === 'edited' ? ' (this zone has Route 53-only edits)' : '')
        + '; Sync from Constellix replaces them.'
        + (dom.r53.last_synced_at ? ' Last copied ' + dom.r53.last_synced_at + '.' : '')
        + ((dom.r53.skipped || []).length ? ' Not copied: ' + dom.r53.skipped.map(x => x.record + ' (' + x.reason + (x.url ? ' → ' + x.url : '') + ')').join('; ') + '.' : ''),
      dnsShowR53Copy: (s.dnsProv || 'constellix') === 'route53' && !!dom.noReplica && !dom.dnsLoading && !dom.saving,
      r53Sync: () => this.dnsR53Sync(),
      // Loading affordance: spinner in the notice bar + shimmer skeleton rows
      // in the (otherwise empty) records card while the zone fetch runs.
      dnsSpin: !!(dom.dnsLoading || dom.saving),
      dnsSkelShow: !!dom.dnsLoading && !(s.dnsRecs || []).length,
      dnsSkelRows: [{}, {}, {}, {}, {}],
      dnsShowActivate: dom.noZone && !dom.dnsLoading,
      activateZone: () => this.activateDnsZone(),
      // Operator zone management — create is the existing per-tab Activate
      // button; this card adds the teardown side for all three zone types.
      ...this.zoneAdminVals(s, dom, d, details, fwdActive),
      // Row editors, delete toggles, add-record: shared with the demo shell.
      ...this.dnsEditorVals(s),
      saveDns: () => this.saveDnsReal(),
      discardDns: () => this.loadDnsZone(),
      zoneReplace: () => this.setState(st => ({
        dnsRecs: this.parseZone(st.zoneText, d.name).map((r, i) => ({ ...r, uid: 'z' + Date.now() + i })),
        dnsDel: [...(st.dnsDel || []), ...st.dnsRecs.filter(x => x.recId).map(x => x.recId)],
        dnsDirty: true, zoneOpen: false, zoneText: '' })),
      exportZone: () => this.exportZoneReal(d.name),
      // No registrar provider → the domain is registered elsewhere: say
      // "External" and collapse the registrar-only rows (expiry, locks, auth
      // code), the Contacts card, and the nameserver Edit (POST /nameservers
      // needs a connected registrar). The nameserver list stays — it comes
      // from the DNS zone and is informational.
      regRegistrar: regLabel,
      regConnected: !!provider, regExternal: !provider,
      // Operator-only registrar edit (legacy Edit Domain's Provider field):
      // pick a registrar connection or mark the domain registered externally.
      regCanEdit: isOpDom,
      openDrgDlg: () => { this.loadRegistrarProviders(); this.setState({ drgOpen: true }); },
      drgOpen: !!s.drgOpen,
      closeDrg: () => this.setState({ drgOpen: false }),
      drgLoading: !!s.drgOpen && this._regProviders === null,
      drgRows,
      nsCanEdit: !!provider,
      // Seed the edit dialog from the CURRENT nameservers (the design mock
      // seeded sample values into real sessions).
      openNsvDlg: () => this.setState({ nsvOpen: true, nsvText: nsReal.join('\n') }),
      regShowAuto: false,
      togAuto: { label: 'Auto-renew', bg: 'var(--rule)', just: 'flex-start', state: '—', flip: () => {} },
      togLock: regToggle('lock', 'Transfer lock', 'lock'),
      togPriv: regToggle('priv', 'WHOIS privacy', 'privacy'),
      nsList: nsReal.map(n => ({ n })),
      saveNsv: () => { const lines = this.state.nsvText.split('\n').map(l => l.trim()).filter(Boolean);
        if (!lines.length) return;
        this.setState({ nsvOpen: false });
        this.api('/domain/' + dom.domainId + '/nameservers', { method: 'POST', body: { nameservers: lines } })
          .then(() => this.loadDomainDetail(dom.domainId)).catch(() => {}); },
      ctLine1: ct.Name + ' · ' + ct.Organization,
      ctLine2: ct.Address + ', ' + ct['City / State'] + ' · ' + ct.Country,
      ctLine3: ct.Email + ' · ' + ct.Phone,
      ctFields: Object.keys(ct).map(label => ({ label, v: (s.ctDraft || {})[label] ?? '',
        on: e => this.setState(st => ({ ctDraft: { ...st.ctDraft, [label]: e.target.value } })) })),
      openCtDlg: () => this.setState({ ctOpen: true, ctDraft: { ...ct } }),
      saveCt: () => { this.setState({ ctOpen: false });
        this.api('/domain/' + dom.domainId + '/contacts', { method: 'POST', body: { contacts: this.state.ctDraft } })
          .then(() => this.loadDomainDetail(dom.domainId)).catch(() => {}); },
      authMark: s.copied === 'auth' ? 'Copied ✓' : (s.authBusy ? 'Fetching…' : 'Copy'),
      authCopy: () => { if (this.state.authBusy) return;
        this.setState({ authBusy: true });
        this.api('/domain/' + dom.domainId + '/auth_code').then(r => {
          const code = typeof r === 'string' ? r : (r && (r.auth_code || r.code || r.message)) || '';
          try { navigator.clipboard.writeText(code); } catch (e) {}
          this.setState({ authBusy: false, copied: 'auth' });
          clearTimeout(this._ct); this._ct = setTimeout(() => this.setState({ copied: '' }), 1400);
        }).catch(() => this.setState({ authBusy: false })); },
      // The alias list + add row only make sense once a Mailgun forwarding
      // zone exists — adding a forward before that just 400s.
      fwdActive, fwdInactive: !fwdActive, fwdLoading: dom.fwdLoading,
      fwdNotice: !!dom.fwdErr, fwdNoticeText: dom.fwdErr,
      // ── Mailgun verification panel (v1 parity) ────────────────────────
      // Mailgun reports every record it needs plus a per-record valid flag;
      // until state === 'active' the domain cannot receive mail, so show the
      // exact records with copy buttons rather than a bare "pending" chip.
      ...(() => {
        const st = dom.fwdStatus || null;
        const verified = !!(st && st.state === 'active');
        const rec = (r, withPriority) => ({
          kind: r.record_type + ' record' + (withPriority && r.priority ? ' (Priority ' + r.priority + ')' : ''),
          name: r.name || d.name, value: r.value || '',
          hasName: !withPriority,
          ok: r.valid === 'valid',
          mark: r.valid === 'valid' ? '✓' : '✕',
          markFg: r.valid === 'valid' ? 'var(--ok)' : 'var(--bad)',
          copyName: () => this.ctxCopy(r.name || d.name, 'record name'),
          copyValue: () => this.ctxCopy(r.value || '', 'record value')
        });
        const sending = (st && Array.isArray(st.sending_dns_records) ? st.sending_dns_records : []).map(r => rec(r, false));
        const receiving = (st && Array.isArray(st.receiving_dns_records) ? st.receiving_dns_records : []).map(r => rec(r, true));
        const anyRecords = sending.length > 0 || receiving.length > 0;
        return {
          fwdVerified: verified,
          // Only nag when forwarding is on, Mailgun says not-active, and we
          // actually have records to show.
          fwdShowVerify: fwdActive && !verified && anyRecords,
          fwdVerifying: !!dom.fwdVerifying,
          fwdSendRecs: sending, fwdRecvRecs: receiving,
          fwdHasSend: sending.length > 0, fwdHasRecv: receiving.length > 0,
          fwdVerifyGo: () => this.verifyForwardingDns(),
          // Auto-inject is only meaningful when the zone lives on Anchor DNS.
          fwdCanInject: fwdActive && !verified && anyRecords && !dom.noZone && !dom.dnsLoading,
          fwdInjectGo: () => this.injectForwardingDns()
        };
      })(),
      activateFwd: () => this.activateForwarding(false),
      addFwd: () => { const a = this.state.fwdAlias.trim(), t = this.state.fwdDest.trim();
        if (!a || !t || !fwdActive) return;
        this.setState({ fwdAlias: '', fwdDest: '' });
        this.api('/domain/' + dom.domainId + '/email-forwards', { method: 'POST',
          body: { name: a.replace(/@.*$/, ''), recipients: t } })
          .then(() => { dom.fwdLoading = false; this.loadForwards(); }).catch(() => {}); },
      fwdRows: (s.fwds || []).map(f => ({ ...f, aliasFull: (f.alias === '*' ? 'anything' : f.alias) + '@' + d.name,
        stFg: f.status === 'Verified' ? 'var(--ok)' : f.status === 'Catch-all' ? 'var(--ink-dim)' : 'var(--warn)',
        // Inline edit (legacy parity): the alias and its recipient list both
        // PUT to the same route id; Mailgun rebuilds the expression + actions.
        editing: s.fwdEdit === f.uid, notEditing: s.fwdEdit !== f.uid,
        startEdit: () => this.setState({ fwdEdit: f.uid, fwdEA: f.alias, fwdED: f.dest, fwdSaving: false }),
        del: async () => {
          if (!(await this.uiConfirm('Delete the forward for ' + f.aliasFull + '?', { label: 'Delete forward', danger: true }))) return;
          this.api('/domain/' + dom.domainId + '/email-forwards/' + f.uid, { method: 'DELETE' })
            .then(() => { dom.fwdLoading = false; this.loadForwards(); }).catch(() => {}); } })),
      fwdEA: s.fwdEA, fwdED: s.fwdED,
      onFwdEA: e => this.setState({ fwdEA: e.target.value }),
      onFwdED: e => this.setState({ fwdED: e.target.value }),
      fwdEditLabel: s.fwdSaving ? 'Saving…' : 'Save',
      fwdEditCancel: () => this.setState({ fwdEdit: '', fwdEA: '', fwdED: '', fwdSaving: false }),
      fwdEditSave: () => this.saveForwardEdit(),
      mgActive, mgInactive: !mgActive, mgLoading: dom.mgLoading,
      mgSetupLabel: (dom.mgLoading && !mgActive) ? 'Setting up…' : 'Set up sending',
      mgRecsLoading: !!(dom.mgLoading && mgActive && mgRecs.length === 0),
      mgNotice: !!dom.mgErr, mgNoticeText: dom.mgErr,
      // The sending host is a subdomain of this domain, and which one matters:
      // Mailgun names are unique platform-wide, so when mg. is already held
      // elsewhere another label is the way through. The legacy dialog asked for
      // it; this keeps that, defaulted to mg.
      mgSub: s.mgSub === undefined ? 'mg' : s.mgSub,
      mgSubSuffix: '.' + d.name,
      onMgSub: e => this.setState({ mgSub: String(e.target.value || '').toLowerCase().replace(/[^a-z0-9.-]/g, '') }),
      // api() resolves with the WP_Error body on a non-2xx, so a bare catch
      // never saw it and a failed setup looked like nothing happened. Show the
      // server's reason in the notice the panel already renders.
      mgSetup: () => {
        const sub = String(s.mgSub === undefined ? 'mg' : s.mgSub).replace(/^[.-]+|[.-]+$/g, '');
        if (!sub) { dom.mgErr = 'Enter a subdomain to send from.'; this.setState({}); return; }
        if (dom.mgLoading) return;
        dom.mgErr = '';
        dom.mgLoading = true;
        this.setState({});
        this.api('/domain/' + dom.domainId + '/mailgun/setup', { method: 'POST', body: { domain: sub + '.' + d.name } })
          .then(res => {
            if (this._domain !== dom) return;
            if (res && res.code) { dom.mgLoading = false; dom.mgErr = res.message || 'Could not set up Mailgun sending.'; this.setState({}); return; }
            // Apply the updated domain in place. loadDomainDetail() rebuilds
            // _domain with info:null, which flashes the setup banner and used
            // to leave DNS/usage/events empty until the Sending tab was
            // clicked again (that's the only place loadMailgun ran).
            if (res && res.domain) dom.info = Object.assign(dom.info || {}, res.domain);
            // loadMailgun() early-returns while mgLoading is true.
            dom.mgLoading = false;
            this.loadMailgun();
            this.loadDnsZone();
          })
          .catch(() => { if (this._domain === dom) { dom.mgLoading = false; dom.mgErr = 'Could not set up Mailgun sending.'; this.setState({}); } }); },
      // Before setup there is no zone yet, so the header follows the subdomain
      // being chosen below rather than always claiming mg.
      mgHost: details.mailgun_zone || (String(s.mgSub === undefined ? 'mg' : s.mgSub).replace(/^[.-]+|[.-]+$/g, '') || 'mg') + '.' + d.name,
      mgSupp: dom.mailgun && dom.mailgun.state ? 'state: ' + dom.mailgun.state : '',
      mgRecs, mgEvents,
      mgHasRecs: mgRecs.length > 0,
      // Same plain-text block the legacy UI copied, so it can be pasted
      // straight into a ticket or handed to a customer's DNS provider.
      mgCopyRecs: () => {
        const mg = dom.mailgun || {};
        const lines = [ 'Mailgun DNS Records for ' + d.name + ':', '' ];
        (mg.sending_dns_records || []).forEach(r => {
          lines.push('Type: ' + (r.record_type || ''), 'Name: ' + (r.name || ''), 'Value: ' + (r.value || ''), '');
        });
        (mg.receiving_dns_records || []).forEach(r => {
          lines.push('Type: ' + (r.record_type || ''), 'Name: ' + (r.name || ''), 'Priority: ' + (r.priority ?? ''), 'Value: ' + (r.value || ''), '');
        });
        this.ctxCopy(lines.join('\n'), 'Mailgun DNS records');
      },
      mgUsagePeriods, mgUsageStats, mgUsageBars,
      mgChartLeave: () => this.setState({ mgHoverIdx: -1 }),
      mgTipShow: !!mgHovered,
      mgTipLeft: mgHovered ? (s.mgHoverX || 0) : 0,
      mgTipTop: mgHovered ? (s.mgHoverY || 0) : 0,
      mgTipBucket: mgHovered ? mgHovered.bucket : '',
      mgTipLine: mgHovered ? (mgHovered.sent + ' sent · ' + mgHovered.delivered + ' delivered · ' + mgHovered.failed + ' failed') : '',
      mgUsageHasData: !!usageSeries.length,
      mgUsageRange: usage ? usage.start + ' — ' + usage.end : (dom.mgUsageLoading ? 'Loading usage…' : ''),
      mgUsageNotice: !!dom.mgUsageErr, mgUsageNoticeText: dom.mgUsageErr,
      // Suppressions dialog (v1 parity: core.php View Suppressions)
      mgOpenSupp: () => { this.setState({ mgSuppOpen: true }); this.loadMailgunSuppressions('bounces'); },
      closeMgSupp: () => this.setState({ mgSuppOpen: false }),
      mgSuppOpen: !!s.mgSuppOpen,
      mgSuppTabs: [['bounces', 'Bounces'], ['unsubscribes', 'Unsubscribes'], ['complaints', 'Complaints'], ['whitelists', 'Allowlist']].map(([id, label]) => ({ label,
        fg: suppType === id ? 'var(--ink)' : 'var(--ink-dim)',
        bg: suppType === id ? 'var(--panel-2)' : 'transparent',
        go: () => this.loadMailgunSuppressions(id) })),
      mgSuppRefresh: () => this.loadMailgunSuppressions(suppType),
      mgSuppRows: suppRows, mgSuppHasRows: suppRows.length > 0,
      mgSuppNotice: !!suppNote, mgSuppNoticeText: suppNote,
      // Deploy dialog (v1 parity: core.php Deploy to…)
      mgOpenDeploy: () => this.setState({ mgDeployOpen: true, mgDepQ: '', mgDepTarget: null, mgDepFrom: '' }),
      closeMgDeploy: () => this.setState({ mgDeployOpen: false }),
      mgDeployOpen: !!s.mgDeployOpen,
      mgDepQ: s.mgDepQ || '', onMgDepQ: e => this.setState({ mgDepQ: e.target.value }),
      mgDepRows: depRows, mgDepHasRows: depRows.length > 0, mgDepNone: depRows.length === 0,
      mgDepPicking: !s.mgDepTarget, mgDepPicked: !!s.mgDepTarget,
      mgDepTargetLabel: s.mgDepTarget ? s.mgDepTarget.name + ' (' + s.mgDepTarget.environment + ')' : '',
      mgDepFrom: s.mgDepFrom || '', onMgDepFrom: e => this.setState({ mgDepFrom: e.target.value }),
      mgDepBack: () => this.setState({ mgDepTarget: null }),
      mgDepSubmit: () => this.deployMailgunReal(),
      mgDepSubmitLabel: s.mgDepBusy ? 'Deploying…' : 'Deploy',
      // Rotate dialog: the domain's own production site starts picked.
      mgOpenRotate: () => {
        const bare = String(d.name || '').toLowerCase().replace(/^www\./, '');
        const pre = {};
        (info.connected_sites || []).forEach(cs => {
          if (String(cs.environment).toLowerCase() === 'production' && String(cs.name || '').toLowerCase().replace(/^www\./, '') === bare) pre[cs.id + '|' + cs.environment] = true;
        });
        this.setState({ mgRotOpen: true, mgRotSel: pre, mgRotDone: false, mgRotResults: [], mgRotTargets: [] });
      },
      closeMgRotate: () => { if (!s.mgRotBusy) this.setState({ mgRotOpen: false }); },
      mgRotOpen: !!s.mgRotOpen,
      mgRotPicking: !s.mgRotDone, mgRotDone: !!s.mgRotDone,
      mgRotRows: rotRows, mgRotHasRows: rotRows.length > 0, mgRotNone: rotRows.length === 0,
      mgRotCount: Object.values(rotSel).filter(Boolean).length,
      mgRotSubmit: () => this.rotateMailgunReal(false),
      mgRotSubmitLabel: s.mgRotBusy ? 'Rotating…' : 'Rotate password',
      mgRotResults: rotResults, mgRotHasResults: rotResults.length > 0,
      mgRotNoResults: !!s.mgRotDone && rotResults.length === 0,
      mgRotCanRetry: !!s.mgRotDone && (s.mgRotResults || []).some(r => !r.success),
      mgRotRetry: () => this.rotateMailgunReal(true),
      mgRotRetryLabel: s.mgRotBusy ? 'Deploying…' : 'Retry deploy',
      // Email log viewer ("View all logs →")
      mgOpenLog: () => { this.mgLogStartDomain(dom); this.setState({ mgLogOpen: true, mgLogQ: '' }); this.loadMailgunLog(dom.logFilter || ''); },
      ...this.mgLogVals()
    };
  }

});
