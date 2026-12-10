// CaptainCore v3 — toast / snackbar feedback (mixin).
// this.toast(text, {kind}) → id; kind: 'loading' | 'success' | 'error' | 'info'.
// 'loading' toasts persist (spinner) until updateToast/dismissToast; others
// auto-dismiss. this.updateToast(id, text, {kind}) flips a loading toast to a
// result. opts.action = { label, go } adds a button (an Undo, say) that runs
// go() and dismisses the toast. Rendered by toastVals() into a fixed stack
// (see app.html).

Object.assign(Component.prototype, {

  toast(text, opts = {}) {
    const id = 't' + Date.now() + Math.floor(Math.random() * 10000);
    const kind = opts.kind || 'info';
    const action = opts.action && opts.action.go ? { label: opts.action.label || 'Undo', go: opts.action.go } : null;
    this.setState(st => ({ toasts: [...(st.toasts || []), { id, text, kind, action }] }));
    // Long messages stay up long enough to read (about 60ms a character, up to 12s).
    const ms = opts.timeout != null ? opts.timeout : (kind === 'loading' ? 0 : Math.min(12000, Math.max(3200, String(text).length * 60)));
    if (ms) { clearTimeout(this._toastTimers && this._toastTimers[id]);
      this._toastTimers = this._toastTimers || {};
      this._toastTimers[id] = setTimeout(() => this.dismissToast(id), ms); }
    return id;
  },

  updateToast(id, text, opts = {}) {
    const kind = opts.kind || 'success';
    this.setState(st => ({ toasts: (st.toasts || []).map(t => t.id === id ? { ...t, text, kind } : t) }));
    // A toast moved back to 'loading' persists like a new loading toast.
    const ms = opts.timeout != null ? opts.timeout : (kind === 'loading' ? 0 : Math.min(12000, Math.max(3200, String(text).length * 60)));
    this._toastTimers = this._toastTimers || {};
    clearTimeout(this._toastTimers[id]);
    if (ms) this._toastTimers[id] = setTimeout(() => this.dismissToast(id), ms);
  },

  dismissToast(id) {
    this.setState(st => ({ toasts: (st.toasts || []).filter(t => t.id !== id) }));
  },

  // ── In-app confirm (replaces window.confirm) ────────────────────────
  // await this.uiConfirm('Delete X? This cannot be undone.', { label, danger, title, sub })
  // → Promise<boolean>. A plain message splits at its first "?" into title +
  // body (a leading statement before the question moves into the body);
  // "\n\n" starts a new paragraph. The action button defaults to the title's
  // verb for Delete / Remove / Revoke, else "Confirm"; danger styling (red
  // button) is inferred from destructive verbs or "cannot be undone". Only
  // one confirm is open at a time — a newer request cancels the older one.
  uiConfirm(msg, opts = {}) {
    if (this._uc && this._uc.resolve) this._uc.resolve(false);
    const text = String(msg == null ? '' : msg);
    let title = opts.title || '', body = text;
    if (!opts.title) {
      const q = text.indexOf('?');
      if (q > -1 && q < 140) {
        let head = text.slice(0, q + 1).trim(); body = text.slice(q + 1).trim();
        const lead = head.lastIndexOf('. ');
        if (lead > -1) { body = (head.slice(0, lead + 1) + (body ? '\n\n' + body : '')); head = head.slice(lead + 2); }
        title = head;
      } else { title = 'Are you sure?'; }
    }
    const verb = (title.match(/^([A-Z][a-z]+)/) || [])[1] || '';
    const destructive = /^(Delete|Remove|Revoke|Kill|Cancel|Overwrite|Migrate)$/.test(verb) || /cannot be undone|OVERWRITES/i.test(text);
    const label = opts.label || (/^(Delete|Remove|Revoke)$/.test(verb) ? verb : 'Confirm');
    return new Promise(resolve => {
      this._uc = { title, sub: opts.sub || '', paras: body.split(/\n\s*\n/).map(t => t.trim()).filter(Boolean), label,
        danger: opts.danger != null ? !!opts.danger : destructive, resolve };
      this.setState({ ucOpen: true });
    });
  },

  ucResolve(ok) {
    const uc = this._uc; this._uc = null;
    this.setState({ ucOpen: false });
    if (uc && uc.resolve) uc.resolve(!!ok);
  },

  confirmVals(s) {
    const uc = s.ucOpen && this._uc ? this._uc : null;
    return {
      ucOpen: !!uc,
      ucTitle: uc ? uc.title : '', ucSub: uc ? uc.sub : '', ucHasSub: !!(uc && uc.sub),
      ucParas: uc ? uc.paras.map(t => ({ t })) : [],
      ucHasBody: !!(uc && uc.paras.length),
      ucLabel: uc ? uc.label : 'Confirm',
      ucBtnBg: uc && uc.danger ? 'var(--bad)' : 'var(--brand)',
      ucGo: () => this.ucResolve(true),
      closeUc: () => this.ucResolve(false)
    };
  },

  toastVals() {
    return (this.state.toasts || []).map(t => ({
      id: t.id, text: t.text,
      spinner: t.kind === 'loading', notSpinner: t.kind !== 'loading',
      dot: t.kind === 'success' ? 'var(--ok)' : t.kind === 'error' ? 'var(--bad)'
        : t.kind === 'loading' ? 'var(--brand)' : 'var(--ink-dim)',
      hasAction: !!t.action, actionLabel: t.action ? t.action.label : '',
      act: () => { this.dismissToast(t.id); if (t.action) t.action.go(); },
      close: () => this.dismissToast(t.id)
    }));
  }

});
