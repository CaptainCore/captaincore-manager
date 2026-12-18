// CaptainCore v3 — Version & Recovery real-data layer (mixin).
// Quicksaves (git version history + update logs merged), restic backups
// (lazy tree + preview + selected-file download), snapshots (tokenized
// links), and the site timeline (process logs). Loaders cache onto
// this._detail; computeDetail() consults them when `real` is set.

Object.assign(Component.prototype, {

  // Always carries the year: these labels sit in long scrolling lists
  // (backups reach back years) where a year-less "Sep 15" is only readable
  // if you tracked how far you scrolled. Shape matches the timeline mocks:
  // "Sep 15, 2026 · 12:21 AM".
  fmtEpoch(epoch) {
    const n = Number(epoch);
    if (!n) return '';
    const d = new Date(n * 1000);
    return d.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })
      + ' · ' + d.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
  },

  // MySQL-style timestamps ("2026-09-11 19:43:02") are written by the CLI and
  // the Manager in UTC, but a space-separated datetime with no zone is parsed
  // as LOCAL time by every browser — which silently shifted every countdown by
  // the viewer's UTC offset. Treat a zone-less string as UTC; leave anything
  // already carrying Z or ±HH:MM alone. Returns epoch seconds, 0 when unusable.
  parseTs(value) {
    if (!value) return 0;
    const str = String(value).trim();
    if (/^\d+$/.test(str)) return Number(str);
    const zoned = /[Zz]$|[+-]\d{2}:?\d{2}$/.test(str);
    const ms = Date.parse(str.replace(' ', 'T') + (zoned ? '' : 'Z'));
    return isNaN(ms) ? 0 : ms / 1000;
  },

  // ── Visual captures (Captures tab) ────────────────────────────
  // GET /site/{id}/{env}/captures → [{capture_id, created_at_friendly,
  // git_commit, pages:[{name,image,image_url}]}] newest first. Cached per
  // environment on this._detail.caps; the render effect self-guards reloads.
  loadCaptures() {
    const real = this._detail;
    if (!real) return;
    real.caps = real.caps || {};
    const env = this.state.env;
    if (real.caps[env] !== undefined) return;
    real.caps[env] = null; // loading
    this.api('/site/' + real.siteId + '/' + env.toLowerCase() + '/captures')
      .then(rows => { if (this._detail === real) { real.caps[env] = Array.isArray(rows) ? rows : []; this.setState({ tick: this.state.tick }); } })
      .catch(() => { if (this._detail === real) { real.caps[env] = []; this.setState({ tick: this.state.tick }); } });
  },

  // Props for the Captures tab + the Overview teaser (spread into computeDetail).
  computeCaptures(real, s) {
    const capsRaw = real && real.caps ? real.caps[s.env] : undefined;
    const loading = !!real && (capsRaw === undefined || capsRaw === null);
    const caps = Array.isArray(capsRaw) ? capsRaw : [];
    const limit = s.capLimit || 60;
    const selId = s.capSel && caps.some(c => String(c.capture_id) === String(s.capSel))
      ? String(s.capSel) : (caps[0] ? String(caps[0].capture_id) : '');
    const sel = caps.find(c => String(c.capture_id) === selId) || null;
    const curEnv = real ? this.currentEnv(real, s) : null;
    const teaserN = curEnv && Number(curEnv.captures) ? Number(curEnv.captures) : 0;
    return {
      capRows: caps.slice(0, limit).map(c => {
        const n = Array.isArray(c.pages) ? c.pages.length : 0;
        return {
          when: c.created_at_friendly || c.created_at,
          hash: String(c.git_commit || '').slice(0, 7),
          pagesN: n + (n === 1 ? ' page' : ' pages'),
          bg: String(c.capture_id) === selId ? 'var(--brand-soft)' : 'transparent',
          fg: String(c.capture_id) === selId ? 'var(--brand-ink)' : 'var(--ink)',
          pick: () => this.setState({ capSel: String(c.capture_id) })
        };
      }),
      capMoreShow: caps.length > limit,
      capMoreLabel: 'Show older (' + (caps.length - limit).toLocaleString() + ' more)',
      capMore: () => this.setState({ capLimit: limit + 200 }),
      capCount: caps.length ? caps.length.toLocaleString() + ' captures' : '',
      capLoading: loading,
      capEmpty: !loading && caps.length === 0,
      capHasSel: !!sel,
      capSelWhen: sel ? (sel.created_at_friendly || '') : '',
      capSelHash: sel && sel.git_commit ? String(sel.git_commit).slice(0, 7) : '',
      capPages: sel ? (Array.isArray(sel.pages) ? sel.pages : []).map(p => ({
        name: p.name || '/',
        url: p.image_url || '',
        open: () => { if (p.image_url) this.safeOpen(p.image_url); },
        // Older captures can be pruned from remote storage — swap the broken
        // image for a quiet note instead of the browser's broken-image icon.
        err: (e) => { const el = e.target; if (el._swapped) return; el._swapped = true; el.style.display = 'none';
          const d = document.createElement('div');
          d.textContent = 'Image no longer available in storage';
          d.style.cssText = 'padding:26px;text-align:center;font:400 var(--fs-125) var(--sans);color:var(--ink-dim)';
          el.parentNode.appendChild(d); }
      })) : [],
      // Overview card: the latest capture's homepage (the 800px thumbnail the
      // capture makes; shown once it loads), when it was taken and the count.
      ...(() => {
        const shot = curEnv && curEnv.screenshots && curEnv.screenshots.large ? curEnv.screenshots.large : '';
        const taken = curEnv && curEnv.screenshot_base ? Number(String(curEnv.screenshot_base).split('_')[0]) : 0;
        const ready = !!shot && this.thumbReady(shot);
        const d = taken ? new Date(taken * 1000) : null;
        const ago = d ? this.agoText(d.getTime()) : '';
        return {
          capTeaserImg: ready ? shot : '', capTeaserHasImg: ready,
          capTeaserWhen: d ? 'Last captured ' + d.toLocaleDateString(undefined, Object.assign({ month: 'short', day: 'numeric' }, d.getFullYear() !== new Date().getFullYear() ? { year: 'numeric' } : {}))
            + ', ' + d.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' }) + (ago ? ' · ' + ago : '') : '',
          capTeaserHasWhen: !!d
        };
      })(),
      capTeaserShow: teaserN > 0,
      capTeaserLabel: teaserN.toLocaleString() + (teaserN === 1 ? ' capture' : ' captures'),
      goCaptures: () => this.goSiteTab('captures')
    };
  },

  // ── Quicksaves (Versions tab) ─────────────────────────────────
  // Keyed by environment: the old `qs !== undefined` guard alone meant the
  // Production list stayed on screen (and in the Versions stat tile) after a
  // switch to Staging.
  loadQuicksaves() {
    const real = this._detail;
    if (!real) return;
    const env = this.state.env;
    if (real.qs !== undefined && real.qsEnv === env) return;
    real.qs = null; // loading
    real.qsEnv = env;
    const bump = () => this.setState({ tick: this.state.tick });
    const q = '?site_id=' + real.siteId + '&environment=' + encodeURIComponent(env);
    Promise.all([
      this.api('/quicksaves/' + q).catch(() => []),
      this.api('/update-logs/' + q).catch(() => [])
    ]).then(([qs, logs]) => {
      if (this._detail !== real || real.qsEnv !== env) return;
      const updatesByHash = {};
      let lastUpdate = null;
      (Array.isArray(logs) ? logs : []).forEach(l => {
        if (l && l.hash_after) updatesByHash[l.hash_after] = l;
        if (l && Number(l.created_at) > Number((lastUpdate || {}).created_at || 0)) lastUpdate = l;
      });
      // The newest managed update run, for the Overview's Updates card.
      real.lastUpdate = lastUpdate;
      real.qs = (Array.isArray(qs) ? qs : []).map(row => {
        const upd = updatesByHash[row.hash];
        const comps = (Number(row.theme_count) || 0) + (Number(row.plugin_count) || 0);
        return {
          hash: row.hash,
          hashShort: String(row.hash || '').slice(0, 7),
          kind: upd ? 'Update' : 'Quicksave',
          desc: upd
            ? ((Number(upd.themes_changed) || 0) + (Number(upd.plugins_changed) || 0)) + ' components updated' + (upd.status === 'failed' ? ' · failed' : '')
            : 'WP ' + (row.core || '?') + ' · ' + comps + ' components',
          files: '',
          when: this.fmtEpoch(row.created_at),
          summary: 'WP ' + (row.core || '?') + ' · ' + (row.theme_count || 0) + ' themes · ' + (row.plugin_count || 0) + ' plugins',
          more: 0,
          _raw: row
        };
      });
      bump();
    });
  },

  loadQuicksaveDetail(hash) {
    const real = this._detail;
    if (!real || !hash) return;
    real.qsDetail = real.qsDetail || {};
    real.qsFiles = real.qsFiles || {};
    if (real.qsDetail[hash] === undefined) {
      real.qsDetail[hash] = null;
      const q = '?site_id=' + real.siteId + '&environment=' + encodeURIComponent(this.state.env);
      this.api('/quicksaves/' + hash + q)
        .then(d => { real.qsDetail[hash] = d || {}; this.setState({ tick: this.state.tick }); })
        .catch(() => { real.qsDetail[hash] = {}; this.setState({ tick: this.state.tick }); });
    }
    if (real.qsFiles[hash] === undefined) {
      real.qsFiles[hash] = null;
      const q = '?site_id=' + real.siteId + '&environment=' + encodeURIComponent(this.state.env);
      this.api('/quicksaves/' + hash + '/changed' + q)
        .then(text => {
          const lines = (typeof text === 'string' ? text.trim() : '').split('\n').filter(Boolean);
          real.qsFiles[hash] = lines.map(line => {
            const parts = line.split('\t');
            return { st: (parts[0] || 'M').charAt(0), path: parts[1] || parts[0], add: '', del: '', _line: line };
          });
          this.setState({ tick: this.state.tick });
        })
        .catch(() => { real.qsFiles[hash] = []; this.setState({ tick: this.state.tick }); });
    }
  },

  loadQsDiff(hash, path) {
    const real = this._detail;
    if (!real || !hash || !path) return;
    real.qsDiff = real.qsDiff || {};
    const key = hash + '|' + path;
    if (real.qsDiff[key] !== undefined) return;
    real.qsDiff[key] = null;
    const q = '?site_id=' + real.siteId + '&environment=' + encodeURIComponent(this.state.env) + '&file=' + encodeURIComponent(path);
    this.api('/quicksaves/' + hash + '/filediff' + q)
      .then(text => {
        let raw = typeof text === 'string' ? text : '';
        // The CLI's --html flag entity-escapes the diff; we render as text nodes.
        raw = raw.replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
        real.qsDiff[key] = raw.split('\n').map(l =>
          [l.startsWith('+') ? 'add' : l.startsWith('-') ? 'del' : 'ctx', l]);
        this.setState({ tick: this.state.tick });
      })
      .catch(() => { real.qsDiff[key] = [['ctx', '(failed to load diff)']]; this.setState({ tick: this.state.tick }); });
  },

  realQuicksaves(real) {
    if (real.qs === null) return [{ hash: '', hashShort: '…', kind: 'Quicksave', desc: 'Loading quicksaves…', files: '', when: '', summary: '', more: 0 }];
    return real.qs || [];
  },

  realQsFiles(real, s) {
    const files = (real.qsFiles && real.qsFiles[s.qsDialog]) || null;
    if (files === null) return [{ path: 'Loading changed files…', st: 'M', add: '', del: '', diff: [['ctx', '']] }];
    const diffs = real.qsDiff || {};
    return files.map(f => {
      const d = diffs[s.qsDialog + '|' + f.path];
      return { ...f, diff: d === null ? [['ctx', 'Loading diff…']] : (d || null) };
    });
  },

  realQsComponents(real, s, kind) {
    const d = real.qsDetail && real.qsDetail[s.qsDialog];
    if (!d) return [{ kind, name: 'Loading…', from: '', to: '', status: '' }];
    const live = (kind === 'theme' ? d.themes : d.plugins) || [];
    const deleted = (kind === 'theme' ? d.themes_deleted : d.plugins_deleted) || [];
    const rows = live.map(c => ({
      kind, name: c.title || c.name || '',
      from: '', to: c.version || '',
      status: c.status || '',
      added: !!c.new,
      updated: !!(c.changed_version || c.changed_status),
      viewFile: null,
      _slug: c.name || ''
    }));
    return rows.concat(deleted.map(c => ({
      kind, name: c.title || c.name || '',
      from: c.version || '', to: '',
      status: c.status || '', deleted: true, viewFile: null, _slug: c.name || ''
    })));
  },

  realNewQuicksave(real) {
    const name = (real.site && real.site.name) || '';
    this.startJob({
      label: 'quicksave', target: name, command: 'quick_backup', siteId: real.siteId,
      dispatch: () => this.api('/sites/cli', { method: 'POST', body: { post_id: Number(real.siteId), command: 'quick_backup', environment: this.state.env } }),
      onFinish: () => { real.qs = undefined; this.loadQuicksaves(); }
    });
  },

  realRollbackAll(real, hash) {
    const name = (real.site && real.site.name) || '';
    this.startJob({
      label: 'rollback', target: name + ' → ' + String(hash).slice(0, 7), command: 'rollback', siteId: real.siteId,
      dispatch: () => this.api('/quicksaves/' + hash + '/rollback', { method: 'POST',
        body: { site_id: Number(real.siteId), environment: this.state.env, version: 'this', type: 'all' } }),
      onFinish: () => { real.qs = undefined; this.loadQuicksaves(); }
    });
  },

  realRollbackComponent(real, hash, comp, version) {
    const name = (real.site && real.site.name) || '';
    this.startJob({
      label: 'rollback', target: (comp._slug || comp.name) + ' → ' + version + ' (' + String(hash).slice(0, 7) + ')',
      command: 'rollback', siteId: real.siteId,
      dispatch: () => this.api('/quicksaves/' + hash + '/rollback', { method: 'POST',
        body: { site_id: Number(real.siteId), environment: this.state.env, version, type: comp.kind, value: comp._slug || comp.name } })
    });
  },

  realRestoreFile(real, hash, path) {
    this.startJob({
      label: 'restore-file', target: path.split('/').pop() + ' from ' + String(hash).slice(0, 7),
      command: 'quicksave_file_restore', siteId: real.siteId,
      dispatch: () => this.api('/sites/cli', { method: 'POST',
        body: { post_id: Number(real.siteId), environment: this.state.env, hash, command: 'quicksave_file_restore', value: path } })
    });
  },

  realSandbox(real, hash) {
    this.api('/quicksaves/' + hash + '/sandbox-token', { method: 'POST',
      body: { site_id: Number(real.siteId), environment: this.state.env.toLowerCase(), include_database: true } })
      .then(res => {
        if (res && res.blueprint_url) window.open('https://playground.wordpress.net/?blueprint-url=' + encodeURIComponent(res.blueprint_url), '_blank');
        else console.warn('sandbox-token unexpected response', res);
      })
      .catch(err => console.warn('sandbox failed', err));
  },

  // ── Restic backups ────────────────────────────────────────────
  // Also feeds the Overview "Backups" stat tile, which is why the overview
  // prefetches this: the daemon answers off a cached list.json (~1s for a
  // 2,000-snapshot repo), so the count + retention start are cheap enough to
  // show without opening the tab. Keyed by environment like loadQuicksaves.
  loadBackups() {
    const real = this._detail;
    if (!real) return;
    const env = this.state.env;
    if (real.backups !== undefined && real.backupsEnv === env) return;
    real.backups = null;
    real.backupsEnv = env;
    real.backupsSince = '';
    this.api('/site/' + real.siteId + '/' + env.toLowerCase() + '/backups')
      .then(rows => {
        if (this._detail !== real || real.backupsEnv !== env) return;
        const list = Array.isArray(rows) ? rows : [];
        real.backups = list.map(b => ({
          id: b.id, idShort: String(b.id || '').slice(0, 8),
          when: b.time ? this.fmtEpoch(this.parseTs(b.time)) : '',
          size: '', files: '', _raw: b
        }));
        // Retention start = the oldest snapshot still in the repo. Scan for the
        // min rather than trusting list order (Site::backups usorts with a bool
        // comparator, so the ordering is newest-first only by accident) and
        // parse with Date — the times carry mixed offsets (Z and -04:00), so a
        // string compare would pick the wrong one.
        let oldest = 0;
        list.forEach(b => {
          const t = b && b.time ? Date.parse(b.time) : NaN;
          if (!isNaN(t) && (oldest === 0 || t < oldest)) oldest = t;
        });
        real.backupsSince = oldest ? new Date(oldest).toLocaleDateString(undefined, { month: 'short', year: 'numeric' }) : '';
        this.setState({ tick: this.state.tick });
      })
      .catch(() => {
        if (this._detail !== real || real.backupsEnv !== env) return;
        real.backups = []; this.setState({ tick: this.state.tick });
      });
  },

  loadBackupTree(backupId) {
    const real = this._detail;
    if (!real || !backupId) return;
    real.bkTree = real.bkTree || {};
    if (real.bkTree[backupId] !== undefined) return;
    real.bkTree[backupId] = null;
    const bump = () => this.setState({ tick: this.state.tick });
    this.api('/sites/' + real.siteId + '/' + this.state.env.toLowerCase() + '/backups/' + backupId)
      .then(url => {
        if (typeof url !== 'string' || url.indexOf('http') !== 0) throw new Error('unexpected backup-get response');
        return fetch(url).then(r => r.json());
      })
      .then(data => { real.bkTree[backupId] = { files: (data && data.files) || [], omitted: (data && data.omitted) || [] }; bump(); })
      .catch(() => { real.bkTree[backupId] = { files: [], omitted: [], error: true }; bump(); });
  },

  // Map the daemon's tree nodes {id,name,size,count,type,path,children,ext}
  // into the design's node shape {p, meta, dir/file, prev, cnt, kb, children}.
  realBkTree(real, s) {
    const bucket = real.bkTree && real.bkTree[s.bkDialog];
    if (bucket === null || bucket === undefined) return [{ p: 'Loading file tree…', meta: '', omitted: true, dir: true }];
    if (bucket.error) return [{ p: '(failed to load file tree)', meta: '', omitted: true, dir: true }];
    const textExt = /^(php|js|css|html|htm|txt|md|json|xml|yml|yaml|ini|log|sql|htaccess|conf|sh|lock)$/i;
    const mapNode = n => {
      const dir = n.type === 'dir';
      const kb = (Number(n.size) || 0) / 1024;
      const dirMeta = [];
      if (Number(n.count) > 1) dirMeta.push(Number(n.count).toLocaleString() + ' files');
      if (Number(n.size) > 0) dirMeta.push(this.fmtStorage(n.size));
      return {
        p: n.path + (dir ? '/' : ''),
        meta: dir ? dirMeta.join(' · ') : this.fmtStorage(n.size),
        dir, file: !dir,
        prev: !dir && (textExt.test(n.ext || '') || /^(png|jpg|jpeg|gif|webp|svg)$/i.test(n.ext || '')),
        cnt: Number(n.count) || 1, kb,
        _ext: n.ext || '',
        children: dir ? (n.children || []).map(mapNode) : undefined
      };
    };
    const rows = (bucket.files || []).map(mapNode);
    const omitted = bucket.omitted;
    if (Array.isArray(omitted)) omitted.forEach(o => rows.push({ p: (typeof o === 'string' ? o : (o && o.path) || 'omitted') + '/', meta: 'omitted — still in the snapshot', omitted: true, dir: true }));
    return rows;
  },

  b64url(path) {
    return btoa(unescape(encodeURIComponent(path))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  },

  loadBackupPreview(path) {
    const real = this._detail;
    const backupId = this.state.bkDialog;
    if (!real || !backupId || !path) return;
    real.bkPreview = real.bkPreview || {};
    const key = backupId + '|' + path;
    if (real.bkPreview[key] !== undefined) return;
    real.bkPreview[key] = null;
    this.api('/sites/' + real.siteId + '/' + this.state.env.toLowerCase() + '/backups/' + backupId + '?file=' + this.b64url(path))
      .then(text => { real.bkPreview[key] = typeof text === 'string' ? text : JSON.stringify(text, null, 2); this.setState({ tick: this.state.tick }); })
      .catch(() => { real.bkPreview[key] = '(failed to load preview)'; this.setState({ tick: this.state.tick }); });
  },

  realBkPreviewLines(real, s) {
    const content = real.bkPreview && real.bkPreview[s.bkDialog + '|' + s.bkPreview];
    if (content === null) return [{ text: 'Loading ' + s.bkPreview + '…' }];
    if (content === undefined) return [{ text: '(no preview loaded)' }];
    return content.split('\n').slice(0, 400).map(text => ({ text }));
  },

  realBackupNow(real) {
    const name = (real.site && real.site.name) || '';
    this.startJob({
      label: 'backup', target: name, command: 'backup', siteId: real.siteId,
      dispatch: () => this.api('/sites/cli', { method: 'POST', body: { post_id: Number(real.siteId), command: 'backup', environment: this.state.env } }),
      onFinish: () => { real.backups = undefined; this.loadBackups(); }
    });
  },

  realBackupDownload(real, s, topSel, flatAll) {
    const files = [], directories = [];
    topSel.forEach(p => {
      const n = flatAll.find(x => x.p === p);
      if (!n || n.omitted) return;
      (n.dir ? directories : files).push(p.replace(/\/$/, ''));
    });
    const email = (window.CC_BOOT || {}).userEmail || '';
    const jobId = this.startJob({
      label: 'backup-download', target: (files.length + directories.length) + ' items → ' + email,
      command: 'backup_download', siteId: real.siteId
    });
    const job = this._jobObjs[jobId];
    this.api('/sites/cli', { method: 'POST', body: {
      post_id: Number(real.siteId), command: 'backup_download', environment: s.env,
      value: { files: JSON.stringify(files), directories: JSON.stringify(directories), backup_id: s.bkDialog }
    } }).then(() => {
      job.stream.push('Download requested — a link will be emailed to ' + email + ' when ready.');
      this.finishJob(job, 'done');
    }).catch(err => { job.stream.push('Error: ' + (err && err.message || err)); this.finishJob(job, 'error'); });
    this.setState({ bkSel: {} });
  },

  // "Download snapshot" from a backup = point-in-time snapshot zip built from that restic backup (--backup-id), emailed. Nothing is restored onto the site.
  realBackupSnapshot(real, s) {
    const b = (real.backups || []).find(x => x.id === s.bkDialog) || {};
    const email = (window.CC_BOOT || {}).userEmail || '';
    this.startJob({
      label: 'snapshot', target: 'point-in-time from ' + (b.idShort || 'backup') + ' → ' + email,
      command: 'snapshot', siteId: real.siteId,
      dispatch: () => this.api('/sites/cli', { method: 'POST', body: {
        post_id: Number(real.siteId), command: 'snapshot', environment: s.env,
        value: email, backup_id: b.id, notes: 'Point-in-time snapshot from backup ' + b.id
      } }),
      onFinish: () => { real.snapshots = undefined; this.loadSnapshots(); }
    });
  },

  // ── Restore to a new site (operators) ─────────────────────────
  // Any backup becomes a new site on one of our servers: POST
  // /sites/{id}/{env}/backups/{backup}/restore-to-server makes the site, the
  // job it returns (`host site create`) streams the backup into its container.
  // The copy sends no mail, runs no cron and is hidden from search engines.
  openRestoreToServer() {
    const real = this._detail, s = this.state;
    if (!real || !s.bkDialog) return;
    const b = (real.backups || []).find(x => x.id === s.bkDialog) || {};
    const slug = String((real.site && (real.site.site || real.site.name)) || 'site').toLowerCase().replace(/\.[a-z.]+$/, '').replace(/[^a-z0-9]/g, '').slice(0, 18);
    const d = b._raw && b._raw.time ? new Date(b._raw.time) : new Date();
    const stamp = String(d.getMonth() + 1).padStart(2, '0') + String(d.getDate()).padStart(2, '0');
    this.loadServers();
    this.setState({ rsOpen: true, rsBackup: b.id || s.bkDialog, rsWhen: b.when || '', rsEnv: s.env, rsName: slug + 'restore' + stamp, rsServer: '', rsCron: false, rsBusy: false });
  },

  submitRestoreToServer() {
    const real = this._detail, s = this.state;
    const servers = this.rsServers();
    const server = servers.find(x => String(x.server_id) === String(s.rsServer)) || servers[0];
    const name = (s.rsName || '').trim();
    if (!real || !server) { this.toast('No server to restore onto', { kind: 'error' }); return; }
    if (!/^[A-Za-z0-9][A-Za-z0-9 ._-]{2,40}$/.test(name)) { this.toast('Give the new site a name of 3 to 40 letters or digits', { kind: 'error' }); return; }
    this.setState({ rsBusy: true });
    const tid = this.toast('Creating ' + name + ' on ' + server.name + '…', { kind: 'loading' });
    this.api('/sites/' + real.siteId + '/' + String(s.rsEnv || 'production').toLowerCase() + '/backups/' + s.rsBackup + '/restore-to-server',
      { method: 'POST', body: { server_id: Number(server.server_id), name, cron: !!s.rsCron } })
      .then(res => {
        if (!res || res.code) throw new Error((res && res.message) || 'Could not create the site');
        this.updateToast(tid, (res.domain || name) + ' created; restoring the backup into it', { kind: 'success', timeout: 6000 });
        this.setState({ rsOpen: false, rsBusy: false, bkDialog: '' });
        this.startJob({ label: 'restore', target: String(s.rsBackup).slice(0, 8) + ' → ' + (res.domain || name), command: 'host site create', siteId: res.site_id,
          environment: 'Production', expand: true, dispatch: () => Promise.resolve(res), onFinish: () => this.loadServers(true) });
      })
      .catch(e => { this.setState({ rsBusy: false }); this.updateToast(tid, (e && e.message) || 'Could not create the site', { kind: 'error', timeout: 8000 }); });
  },

  rsServers() {
    const list = (this._srv && this._srv.list) || [];
    return list.filter(x => x.status !== 'retired' && x.status !== 'draining');
  },

  restoreVals(s) {
    const isOp = ((window.CC_BOOT && window.CC_BOOT.dcRole) || 'operator') === 'operator';
    const base = { bkDlgCanRestore: isOp && !!this._detail, bkDlgRestore: () => this.openRestoreToServer() };
    if (!s.rsOpen) return { ...base, rsOpen: false };
    const servers = this.rsServers();
    const picked = servers.find(x => String(x.server_id) === String(s.rsServer)) || servers[0];
    const site = (this._detail && this._detail.site && this._detail.site.name) || 'this site';
    return {
      ...base, rsOpen: true, rsIllo: this.illo('container'),
      rsTitle: 'Restore to a new site',
      rsFrom: site + ' · ' + String(s.rsEnv || 'Production').toLowerCase() + ' backup ' + String(s.rsBackup || '').slice(0, 8) + (s.rsWhen ? ' · ' + s.rsWhen : ''),
      rsName: s.rsName || '', onRsName: e => this.setState({ rsName: e.target.value }),
      rsLoading: !this._srv, rsNoServers: !!this._srv && servers.length === 0,
      rsServers: servers.map(x => ({ label: x.name, desc: (x.sites || 0) + ' sites · ' + (x.address || ''),
        bd: picked && picked.server_id === x.server_id ? 'var(--brand)' : 'var(--rule)', bg: picked && picked.server_id === x.server_id ? 'var(--brand-soft)' : 'var(--paper)',
        mark: picked && picked.server_id === x.server_id ? '✓' : '', pick: () => this.setState({ rsServer: x.server_id }) })),
      rsCronMark: s.rsCron ? '✓' : '', rsCronBg: s.rsCron ? 'var(--brand)' : 'var(--paper)',
      rsCronToggle: () => this.setState({ rsCron: !s.rsCron }),
      rsSubmitLabel: s.rsBusy ? 'Creating…' : 'Restore to new site',
      rsClose: () => this.setState({ rsOpen: false }),
      rsSubmit: () => { if (!s.rsBusy) this.submitRestoreToServer(); }
    };
  },

  // ── Snapshots ─────────────────────────────────────────────────
  loadSnapshots() {
    const real = this._detail;
    if (!real || real.snapshots !== undefined) return;
    real.snapshots = null;
    this.api('/site/' + real.siteId + '/snapshots')
      .then(byEnv => {
        const rows = (byEnv && byEnv[this.state.env]) || [];
        real.snapshots = rows.map(r => this.mapSnapshot(real, r));
        this.setState({ tick: this.state.tick });
      })
      .catch(() => { real.snapshots = []; this.setState({ tick: this.state.tick }); });
  },

  // ── Kinsta backups (MyKinsta's Backups page) ──────────────────
  // For Kinsta-hosted environments: Kinsta's own daily, system and manual
  // backups, "Back up now" (a manual backup, up to 5 per environment),
  // delete a manual one, and restore one onto this or (from production)
  // another environment. Each action follows Kinsta's operation in the
  // Activity panel (trackProviderOp) until it lands.

  kbKey(real, env) { return String(real.siteId) + ':' + String(env || '').toLowerCase(); },

  loadKinstaBackups(force) {
    const real = this._detail;
    const env = this.state.env;
    if (!real || !env || !real.site) return;
    const envRow = real.envs && real.envs.find(e => e.environment === env);
    const host = (envRow && envRow.host) || real.site.provider || '';
    if (host !== 'kinsta') return;
    const key = this.kbKey(real, env);
    real.kb = real.kb || {};
    if (real.kb[key] && !force && (real.kb[key].loading || real.kb[key].data)) return;
    const prev = real.kb[key] && real.kb[key].data;
    real.kb[key] = { loading: true, data: prev || null, err: '' };
    this.api('/sites/' + real.siteId + '/' + String(env).toLowerCase() + '/kinsta-backups').then(r => {
      if (!r || r.code) throw new Error((r && r.message) || 'Could not load the Kinsta backups.');
      real.kb[key] = { loading: false, data: r, err: '' };
      this.setState({ tick: this.state.tick });
    }).catch(e => {
      real.kb[key] = { loading: false, data: prev || null, err: (e && e.message && e.message !== 'auth') ? e.message : 'Could not load the Kinsta backups.' };
      this.setState({ tick: this.state.tick });
    });
  },

  // One Kinsta operation as an Activity line that stays running until
  // Kinsta finishes, then refreshes the list (and syncs a restored env).
  kbRun(real, label, lines, request, opts) {
    const jobId = this.startJob({ label: 'kinsta', target: label, command: 'kinsta', siteId: real.siteId });
    const job = this._jobObjs[jobId];
    job.doneText = opts.doneText;
    job.onDone = () => this.loadKinstaBackups(true);
    request.then(res => {
      if (!res || res.code || !res.operation_id) {
        job.stream.push('Error: ' + ((res && res.message) || 'Kinsta did not accept the request.'));
        this.finishJob(job, 'error');
        return;
      }
      lines.forEach(l => job.stream.push(l));
      this.trackProviderOp(job, res.operation_id, real.siteId, 0, opts.target || null);
    }).catch(err => { job.stream.push('Error: ' + ((err && err.message) || err)); this.finishJob(job, 'error'); });
    return jobId;
  },

  kbBackupNow(real, env) {
    const note = String(this.state.kbNote || '').trim();
    const label = env + ' of ' + ((real.site && real.site.name) || '');
    this.setState({ kbNote: '' });
    this.kbRun(real, label,
      ['Kinsta is making a manual backup of ' + env + (note ? ' ("' + note + '")' : '') + ': files, database and settings.', 'It usually takes a minute or two, and several minutes for a large site. The site stays up.'],
      this.api('/sites/' + real.siteId + '/' + env.toLowerCase() + '/kinsta-backups', { method: 'POST', body: { note } }),
      { doneText: 'Done. The backup is in the list now' });
  },

  kbRestore(real, env, b, target) {
    const siteLabel = (real.site && real.site.name) || '';
    const when = this.fmtEpoch(b.created_at);
    const prod = /^production$/i.test(target);
    const title = 'Restore ' + target + ' to ' + when + '?';
    this.uiConfirm(title + ' This replaces ' + target + '\'s files, database and settings with this ' + env + ' backup (' + b.type_label.toLowerCase() + (b.note ? ', ' + b.note.toLowerCase() : '') + '). Kinsta backs up ' + target + ' first, so the restore can be undone from this list.', {
      title, label: 'Restore ' + target, danger: prod
    }).then(ok => {
      if (!ok) return;
      this.kbRun(real, env + ' backup → ' + target + ' of ' + siteLabel,
        ['Kinsta is restoring the ' + env + ' backup from ' + when + ' onto ' + target + '.', 'This usually takes a few minutes. ' + target + ' may be briefly unavailable near the end.'],
        this.api('/sites/' + real.siteId + '/' + env.toLowerCase() + '/kinsta-backups/' + b.id + '/restore', { method: 'POST', body: { target } }),
        { doneText: 'Done. ' + target + ' is restored', target: { siteId: real.siteId, environment: target, name: siteLabel } });
    });
  },

  kbDelete(real, env, b) {
    const when = this.fmtEpoch(b.created_at);
    const title = 'Delete the manual backup from ' + when + '?';
    this.uiConfirm(title + ' It cannot be undone.', { title, label: 'Delete' }).then(ok => {
      if (!ok) return;
      this.kbRun(real, 'manual backup of ' + env,
        ['Kinsta is deleting the manual backup from ' + when + '.'],
        this.api('/sites/' + real.siteId + '/' + env.toLowerCase() + '/kinsta-backups/' + b.id, { method: 'DELETE' }),
        { doneText: 'Deleted' });
    });
  },

  computeKinstaBackups(real, s) {
    const off = { kbShow: false, kbRows: [] };
    if (!real || !real.site || !s.env) return off;
    const envRow = real.envs && real.envs.find(e => e.environment === s.env);
    const host = (envRow && envRow.host) || real.site.provider || '';
    if (host !== 'kinsta') return off;
    const env = s.env;
    const st = (real.kb || {})[this.kbKey(real, env)];
    if (!st) { setTimeout(() => this.loadKinstaBackups(), 0); return { ...off, kbShow: true, kbTitle: 'Kinsta backups · ' + env, kbLoading: true, kbSub: '' }; }
    const d = st.data;
    const all = d ? d.backups : [];
    const showAll = s.kbAll === this.kbKey(real, env);
    const rows = showAll ? all : all.slice(0, 8);
    const full = !!d && d.manual_count >= d.manual_limit;
    const targets = d ? d.restore_to : [];
    return {
      kbShow: true,
      kbTitle: 'Kinsta backups · ' + env,
      kbSub: d ? 'Kept by Kinsta: daily backups for at least 14 days, plus up to ' + d.manual_limit + ' manual backups (' + d.manual_count + ' of ' + d.manual_limit + ' made). A restore replaces files, database and settings.' : '',
      kbLoading: !!st.loading && !d,
      kbErr: st.err || '', kbHasErr: !!st.err,
      kbEmpty: !!d && !all.length,
      kbNote: s.kbNote || '', onKbNote: e => this.setState({ kbNote: e.target.value }),
      kbNoteKey: e => { if (e.key === 'Enter' && !full) { e.preventDefault(); this.kbBackupNow(real, env); } },
      kbCanBackup: !!d && !full,
      kbFull: full,
      kbFullText: full ? 'All ' + d.manual_limit + ' manual backups are used. Delete one to make room.' : '',
      // Kinsta restores only into an environment that exists.
      kbNoStaging: !!d && /^production$/i.test(env) && targets.length < 2,
      kbNoStagingText: 'To restore a backup into a staging copy instead of production, create a staging environment first: Deploy → Pull to staging.',
      kbBackupNow: () => this.kbBackupNow(real, env),
      kbRefresh: () => this.loadKinstaBackups(true),
      kbRows: rows.map(b => ({
        key: 'kb' + b.id,
        type: b.type_label, typeBg: b.manual ? 'var(--brand-soft)' : 'var(--panel-2)', typeFg: b.manual ? 'var(--brand-ink)' : 'var(--ink-dim)',
        when: this.fmtEpoch(b.created_at), note: b.note || '',
        restores: targets.map(t => ({ label: 'Restore to ' + t, fg: /^production$/i.test(t) ? 'var(--bad)' : 'var(--brand-ink)', go: () => this.kbRestore(real, env, b, t) })),
        canDelete: !!b.manual, del: () => this.kbDelete(real, env, b)
      })),
      kbMore: !showAll && all.length > 8, kbMoreLabel: 'Show all ' + all.length,
      kbShowAll: () => this.setState({ kbAll: this.kbKey(real, env) })
    };
  },

  mapSnapshot(real, r) {
    const boot = window.CC_BOOT || {};
    const now = Date.now() / 1000;
    const exp = this.parseTs(r.expires_at);
    const hoursLeft = exp ? Math.floor((exp - now) / 3600) : 0;
    // The download route's last segment is [a-zA-Z0-9-]+ and the handler
    // appends the extension itself, so the ".zip" has to come off or the URL
    // matches no route at all (rest_no_route 404). The emailed link and the
    // legacy dashboard have always trimmed it the same way.
    const fileSeg = String(r.snapshot_name || '').replace(/\.zip$/i, '');
    return {
      id: String(r.snapshot_id), name: r.snapshot_name || ('snapshot-' + r.snapshot_id),
      when: this.fmtEpoch(r.created_at), size: this.fmtStorage(r.storage),
      filter: r.notes || '', expires: exp && exp > now ? (hoursLeft > 0 ? hoursLeft + 'h' : '<1h') : 'expired',
      _real: true, _token: r.token,
      _url: r.token && fileSeg ? (boot.restRoot + 'captaincore/v1/site/' + real.siteId + '/snapshots/' + r.snapshot_id + '-' + r.token + '/' + encodeURIComponent(fileSeg)) : ''
    };
  },

  realSnapshots(real) {
    if (real.snapshots === null) return [{ id: '', name: 'Loading snapshots…', when: '', size: '', filter: '', expires: 'expired' }];
    return real.snapshots || [];
  },

  realSnapshotLink(real, sn) {
    this.api('/sites/' + real.siteId + '/snapshot-link/' + sn.id)
      .then(res => {
        if (res && res.token) {
          const idx = (real.snapshots || []).findIndex(x => x.id === sn.id);
          if (idx >= 0) real.snapshots[idx] = this.mapSnapshot(real, {
            snapshot_id: sn.id, snapshot_name: sn.name, created_at: 0,
            storage: 0, notes: sn.filter, token: res.token, expires_at: res.expires_at
          });
          if (idx >= 0) { real.snapshots[idx].when = sn.when; real.snapshots[idx].size = sn.size; }
          this.setState({ tick: this.state.tick });
        }
      })
      .catch(err => console.warn('snapshot-link failed', err));
  },

  realCreateSnapshot(real, s) {
    const email = (window.CC_BOOT || {}).userEmail || '';
    const filterMap = { Everything: null, Database: ['database'], Themes: ['themes'], Plugins: ['plugins'], Uploads: ['uploads'] };
    const filters = filterMap[s.snapFilter] || null;
    const body = { post_id: Number(real.siteId), command: 'snapshot', environment: s.env, value: email, notes: s.snapFilter };
    if (filters) body.filters = filters;
    this.startJob({
      label: 'snapshot', target: s.snapFilter + ' · ' + ((real.site && real.site.name) || ''), command: 'snapshot', siteId: real.siteId,
      dispatch: () => this.api('/sites/cli', { method: 'POST', body }),
      onFinish: () => { real.snapshots = undefined; this.loadSnapshots(); }
    });
  },

  // ── Timeline (process logs) ───────────────────────────────────
  loadTimeline() {
    const real = this._detail;
    if (!real || real.timeline !== undefined) return;
    real.timeline = null;
    this.api('/sites/' + real.siteId + '/timeline')
      .then(rows => {
        real.timeline = (Array.isArray(rows) ? rows : []).map(r => ({
          uid: r.process_log_id,
          text: r.description_raw
            || (r.description ? String(r.description).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim() : '')
            || (r.name ? String(r.name) : '')
            || (Array.isArray(r.files) && r.files.length ? r.files.length + ' file change(s)' : ''),
          // description arrives server-rendered (Parsedown markdown → HTML,
          // same data v1 trusts with v-html); text above stays the raw
          // markdown for the edit flow.
          html: (r.description && String(r.description).trim()) || '',
          who: r.author || 'System',
          when: this.fmtEpoch(r.created_at),
          _raw: r
        }));
        this.setState({ tick: this.state.tick });
      })
      .catch(() => { real.timeline = []; this.setState({ tick: this.state.tick }); });
  },

  reloadTimeline() {
    if (this._detail) { this._detail.timeline = undefined; this.loadTimeline(); }
  },

  realTimelineAdd(real, text, files) {
    const body = { site_ids: [Number(real.siteId)], process_id: 0, description: text };
    if (files && files.length) body.files = files;
    this.api('/process-logs', { method: 'POST', body })
      .then(() => this.reloadTimeline())
      .catch(err => console.warn('timeline add failed', err));
  },

  realTimelineEdit(real, row, text, files) {
    this.api('/process-logs/' + row.uid).then(log => {
      log.description_raw = text;
      // Always send the full attachment set in the assign_files input shape —
      // the round-tripped GET shape uses file_path, and any UI adds/removals
      // live in the passed list (seeded at startEdit).
      log.files = (files || []).map(f => f.path ? f : this.tlFileToPayload(f));
      return this.api('/process-logs/' + row.uid, { method: 'POST', body: log });
    }).then(() => this.reloadTimeline())
      .catch(err => console.warn('timeline edit failed', err));
  },

  realTimelineDelete(real, row) {
    this.api('/process-logs/' + row.uid, { method: 'DELETE' })
      .then(() => this.reloadTimeline())
      .catch(err => console.warn('timeline delete failed', err));
  },

  // ── Timeline file diffs ───────────────────────────────────────
  // Attachments are stored per process log as file rows with pre-computed
  // hunks (line_start / context_before / removed / added / context_after —
  // the /captaincore-log contract). The dialog below renders those hunks;
  // the attach form computes them client-side from two pasted versions.

  // Map a REST file row (file_path/hunks/…) to the assign_files input shape.
  tlFileToPayload(f) {
    return { path: f.file_path || f.path || '', change_type: f.change_type || 'modified',
      hunks: f.hunks || [], lines_added: f.lines_added || 0, lines_removed: f.lines_removed || 0 };
  },

  // Line-diff two texts into the hunk format. LCS on the changed middle when
  // affordable; one whole-block hunk for very large inputs. Each maximal run
  // of changed lines becomes one hunk (the format can't interleave context
  // inside a hunk), with up to 2 context lines each side.
  tlComputeHunks(orig, patched) {
    const split = t => { const v = String(t || '').replace(/\r\n/g, '\n'); return v === '' ? [] : v.split('\n'); };
    const a = split(orig), b = split(patched);
    let pre = 0;
    while (pre < a.length && pre < b.length && a[pre] === b[pre]) pre++;
    let sufA = a.length, sufB = b.length;
    while (sufA > pre && sufB > pre && a[sufA - 1] === b[sufB - 1]) { sufA--; sufB--; }
    const midA = a.slice(pre, sufA), midB = b.slice(pre, sufB);
    if (!midA.length && !midB.length) return [];
    let ops;
    if (midA.length * midB.length <= 250000) {
      const m = midA.length, n = midB.length;
      const dp = Array.from({ length: m + 1 }, () => new Array(n + 1).fill(0));
      for (let i = m - 1; i >= 0; i--)
        for (let j = n - 1; j >= 0; j--)
          dp[i][j] = midA[i] === midB[j] ? dp[i + 1][j + 1] + 1 : Math.max(dp[i + 1][j], dp[i][j + 1]);
      ops = [];
      let i = 0, j = 0;
      while (i < m && j < n) {
        if (midA[i] === midB[j]) { ops.push({ t: ' ', l: midA[i] }); i++; j++; }
        else if (dp[i + 1][j] >= dp[i][j + 1]) { ops.push({ t: '-', l: midA[i] }); i++; }
        else { ops.push({ t: '+', l: midB[j] }); j++; }
      }
      while (i < m) ops.push({ t: '-', l: midA[i++] });
      while (j < n) ops.push({ t: '+', l: midB[j++] });
    } else {
      ops = [...midA.map(l => ({ t: '-', l })), ...midB.map(l => ({ t: '+', l }))];
    }
    const full = [
      ...a.slice(0, pre).map(l => ({ t: ' ', l })),
      ...ops,
      ...a.slice(sufA).map(l => ({ t: ' ', l }))
    ];
    const hunks = [];
    let k = 0, oldLine = 1;
    while (k < full.length) {
      if (full[k].t === ' ') { k++; oldLine++; continue; }
      let end = k;
      while (end < full.length && full[end].t !== ' ') end++;
      const removed = [], added = [];
      for (let x = k; x < end; x++) (full[x].t === '-' ? removed : added).push(full[x].l);
      const ctxBefore = [];
      for (let x = k - 1; x >= 0 && ctxBefore.length < 2 && full[x].t === ' '; x--) ctxBefore.unshift(full[x].l);
      const ctxAfter = [];
      for (let x = end; x < full.length && ctxAfter.length < 2 && full[x].t === ' '; x++) ctxAfter.push(full[x].l);
      hunks.push({ line_start: Math.max(1, oldLine - ctxBefore.length), context_before: ctxBefore,
        removed, added, context_after: ctxAfter });
      oldLine += removed.length;
      k = end;
    }
    return hunks;
  },

  // Bindings for the code-diff dialog + the attach-a-diff form (spread into
  // computeDetail's return). The form is shared: tlAttachFor is 'new' when
  // opened from the composer, the row uid when opened from a row's editor.
  computeTlDiff(real, s) {
    const rows = real && Array.isArray(real.timeline) ? real.timeline : [];
    const log = rows.find(t => t.uid === s.plfUid);
    const files = log ? ((log._raw && log._raw.files) || []) : [];
    const open = !!(s.plfUid && files.length);
    const idx = Math.min(s.plfIdx || 0, Math.max(0, files.length - 1));
    const cur = open ? files[idx] : null;
    const nameOf = p => String(p || '').split('/').pop();
    const dirOf = p => String(p || '').split('/').slice(0, -1).join('/');
    const diffRows = [];
    if (cur) (cur.hunks || []).forEach((h, hi) => {
      if (hi) diffRows.push({ no: '', m: '', text: '⋯', bg: 'transparent', fg: 'var(--ink-dim)', mFg: 'var(--ink-dim)' });
      const push = (m, no, text) => diffRows.push({
        no: String(no), m, text: String(text),
        bg: m === '-' ? 'var(--bad-soft)' : m === '+' ? 'var(--ok-soft)' : 'transparent',
        fg: m === ' ' ? 'var(--ink-dim)' : 'var(--ink)',
        mFg: m === '-' ? 'var(--bad)' : m === '+' ? 'var(--ok)' : 'var(--ink-dim)'
      });
      let oldLine = h.line_start || 1, newLine = h.line_start || 1;
      (h.context_before || []).forEach(l => { push(' ', oldLine, l); oldLine++; newLine++; });
      (h.removed || []).forEach(l => { push('-', oldLine, l); oldLine++; });
      (h.added || []).forEach(l => { push('+', newLine, l); newLine++; });
      (h.context_after || []).forEach(l => { push(' ', oldLine, l); oldLine++; newLine++; });
    });
    const chip = (f, rm) => ({ name: nameOf(f.path || f.file_path), plus: f.lines_added ? '+' + f.lines_added : '',
      minus: f.lines_removed ? '−' + f.lines_removed : '', rm });
    const pendingNew = s.tlNewFiles || [];
    const pendingEdit = s.tlEditFiles || [];
    const atKey = String(s.tlAttachFor || '');
    const seedRef = el => { if (el && el._forKey !== atKey) { el._forKey = atKey; el.value = ''; } };
    return {
      plfShow: open,
      closePlf: () => this.setState({ plfUid: 0 }),
      plfTitle: cur ? 'code-diff — ' + nameOf(cur.file_path) : 'code-diff',
      plfCountLabel: files.length + (files.length === 1 ? ' file' : ' files'),
      plfList: files.map((f, i) => ({
        name: nameOf(f.file_path), dir: dirOf(f.file_path),
        plus: f.lines_added ? '+' + f.lines_added : '', minus: f.lines_removed ? '−' + f.lines_removed : '',
        bg: i === idx ? 'var(--panel-2)' : 'transparent',
        select: () => this.setState({ plfIdx: i })
      })),
      plfPath: cur ? 'File: ' + cur.file_path : '',
      plfOrig: cur ? '--- ' + nameOf(cur.file_path) + ' (original)' : '',
      plfPatched: cur ? '+++ ' + nameOf(cur.file_path) + ' (patched)' : '',
      plfRows: diffRows,
      plfEmpty: !!cur && !diffRows.length,
      plfStatRemoved: cur && cur.lines_removed ? '− ' + cur.lines_removed + ' removed' : '',
      plfStatAdded: cur && cur.lines_added ? '+ ' + cur.lines_added + ' added' : '',
      // ── attach-a-diff form ──
      tlAtNewOpen: atKey === 'new',
      tlAtEditOpen: !!(atKey && atKey !== 'new'),
      openTlAtNew: () => this.setState({ tlAttachFor: 'new', tlAtPath: '', tlAtOrig: '', tlAtPatched: '' }),
      openTlAtEdit: () => this.setState({ tlAttachFor: s.tlEdit, tlAtPath: '', tlAtOrig: '', tlAtPatched: '' }),
      cancelTlAt: () => this.setState({ tlAttachFor: 0 }),
      onTlAtPath: e => this.setState({ tlAtPath: e.target.value }),
      onTlAtOrig: e => this.setState({ tlAtOrig: e.target.value }),
      onTlAtPatched: e => this.setState({ tlAtPatched: e.target.value }),
      tlAtPathRef: seedRef, tlAtOrigRef: seedRef, tlAtPatchedRef: seedRef,
      tlAtSubmit: () => {
        const st = this.state;
        const path = (st.tlAtPath || '').trim();
        if (!path) { if (this.toast) this.toast('A file path is required.', { kind: 'error' }); return; }
        const orig = st.tlAtOrig || '', patched = st.tlAtPatched || '';
        const hunks = this.tlComputeHunks(orig, patched);
        if (!hunks.length) { if (this.toast) this.toast('The two versions are identical — nothing to attach.', { kind: 'error' }); return; }
        const file = {
          path,
          change_type: !orig.trim() ? 'added' : !patched.trim() ? 'removed' : 'modified',
          hunks,
          lines_added: hunks.reduce((n, h) => n + h.added.length, 0),
          lines_removed: hunks.reduce((n, h) => n + h.removed.length, 0)
        };
        if (st.tlAttachFor === 'new') this.setState({ tlNewFiles: [...(st.tlNewFiles || []), file], tlAttachFor: 0 });
        else this.setState({ tlEditFiles: [...(st.tlEditFiles || []), file], tlFilesDirty: true, tlAttachFor: 0 });
      },
      tlNewChips: pendingNew.map((f, i) => chip(f, () =>
        this.setState(st => ({ tlNewFiles: (st.tlNewFiles || []).filter((_, x) => x !== i) })))),
      tlNewChipsShow: !!pendingNew.length,
      tlEditChips: pendingEdit.map((f, i) => chip(f, () =>
        this.setState(st => ({ tlEditFiles: (st.tlEditFiles || []).filter((_, x) => x !== i), tlFilesDirty: true })))),
      tlEditChipsShow: !!pendingEdit.length
    };
  }

});
