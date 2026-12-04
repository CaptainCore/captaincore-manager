// CaptainCore v3 — application logic. Forked 2026-07-16 from the Claude Design
// project "Anchor Hosting UI Revamp" (Anchor Home.dc.html); hand-maintained since.
// Evaluated by the DC runtime (public/js/v3/support.js); companion mixins in
// this directory extend Component.prototype after this class definition.

// New-site dialog: v1's Kinsta datacenter list (core.php `datacenters`) and the
// default Kinsta provider row (v1 hardcodes provider_id "1" the same way).
const NS_KINSTA_PROVIDER = 1;
// City-center coordinates feed the nearest-datacenter picker (great-circle
// distance is a proxy for latency; plenty for choosing between regions).
const NS_DATACENTERS = [
  ['us-ashburn-1', 'Ashburn (US East)', 39.04, -77.49], ['us-chicago-1', 'Chicago (US Central)', 41.88, -87.63],
  ['us-phoenix-1', 'Phoenix (US West)', 33.45, -112.07], ['us-sanjose-1', 'San Jose (US West)', 37.34, -121.89],
  ['ca-montreal-1', 'Montreal (CA East)', 45.50, -73.57], ['ca-toronto-1', 'Toronto (CA East)', 43.65, -79.38],
  ['af-johannesburg-1', 'Johannesburg (ZA)', -26.20, 28.05], ['ap-batam-1', 'Batam (ID)', 1.05, 104.03],
  ['ap-melbourne-1', 'Melbourne (AU)', -37.81, 144.96], ['ap-mumbai-1', 'Mumbai (IN)', 19.08, 72.88],
  ['ap-osaka-1', 'Osaka (JP)', 34.69, 135.50], ['ap-seoul-1', 'Seoul (KR)', 37.57, 126.98],
  ['ap-singapore-2', 'Singapore (SG)', 1.35, 103.82], ['ap-sydney-1', 'Sydney (AU)', -33.87, 151.21],
  ['ap-tokyo-1', 'Tokyo (JP)', 35.68, 139.69], ['eu-amsterdam-1', 'Amsterdam (NL)', 52.37, 4.90],
  ['eu-frankfurt-1', 'Frankfurt (DE)', 50.11, 8.68], ['eu-madrid-1', 'Madrid (ES)', 40.42, -3.70],
  ['eu-milan-1', 'Milan (IT)', 45.46, 9.19], ['eu-paris-1', 'Paris (FR)', 48.86, 2.35],
  ['eu-stockholm-1', 'Stockholm (SE)', 59.33, 18.07], ['eu-zurich-1', 'Zurich (CH)', 47.38, 8.54],
  ['il-jerusalem-1', 'Jerusalem (IL)', 31.77, 35.21], ['me-riyadh-1', 'Riyadh (SA)', 24.71, 46.68],
  ['sa-santiago-1', 'Santiago (CL)', -33.45, -70.67], ['sa-saopaulo-1', 'Sao Paulo (BR)', -23.55, -46.63],
  ['uk-london-1', 'London (GB)', 51.51, -0.13]
].map(([value, title, lat, lng]) => ({ value, title, lat, lng }));

class Component extends DCLogic {
  state = {
    route: 'home', theme: null, dockOpen: false, paletteOpen: false, ctxMenu: null, helpOpen: false,
    palQuery: '', palIdx: 0, tick: 0,
    // Sites view (Table/Cards/List) boots from the user's stored default
    // (right-click the view toggle to set it).
    view: (() => { try { const v = localStorage.getItem('cc-sites-view'); return ['table', 'cards', 'list'].includes(v) ? v : 'table'; } catch (e) { return 'table'; } })(),
    q: '', fProv: 'Any', fServer: 'Any', fHealth: 'All', sel: {},
    fUnassigned: false, fRemoved: false, fBackup: 'Any', fCore: 'Any', fNet: 'Any', fEmail: 'Any', fTheme: 'Any',
    fPlugin: 'Any', fPlugVer: 'Any', fPlugStatus: 'Any', fPlugIs: 'IS', fPlugVerIs: 'IS',
    fThemeVer: 'Any', fThemeStatus: 'Any', fThemeIs: 'IS', fThemeVerIs: 'IS', fPlugHash: '', fThemeHash: '', fOp: 'AND', labelsSel: {},
    siteId: null, siteTab: 'overview', env: 'Production', addonKind: 'plugins',
    capSel: '', capLimit: 60,
    rgHash: '', rgDetail: null, rgLoading: false, rgOpenIdx: -1,
    toolDlg: '', httpsWww: false, lnDomain: '', mgUrl: '', mgUpdateUrls: true,
    esId: 0, esCode: '', esDate: '', esTime: '', esErr: '', esBusy: false,
    mtName: '', mtLink: '', mtSubject: '', mtStatus: '', mtAction: '',
    qsOpen: '', bkOpen: '', logFile: 'error.log', copied: '',
    qsFile: '', diffMode: 'unified', bkDirs: { 'wp-content/': true }, bkPreview: '', bkSel: {},
    qsDialog: '', qsView: 'components', rbComp: '', bkDialog: '', shared: null, shareDraft: '',
    deployConfirm: '', ptoOpen: false, ptoTargets: null, ptoQ: '', ptoSel: null, epOpen: false, delOpen: false, rmOpen: false, ucOpen: false,
    timeline: null, tlDraft: '', tlEdit: 0, tlEditText: '',
    nsOpen: false, nsPath: 'kinsta', nsName: '', nsNotes: '', nsAddr: '', nsUser: '', nsPass: '', nsProviderId: '',
    nsProto: 'sftp', nsPort: '22', nsHome: '',
    nsDc: 'Ashburn (US East)', nsClone: 'None (fresh install)', nsStart: 'fresh', nsDcGroup: '', nsNameTouched: false,
    nsVerify: 'ok', ddRect: null,
    nsShared: [], nsCustomerId: '', nsBillingId: '',
    nsDomain: '', nsErrors: [], nsBusy: false,
    pmOpen: false, pmHours: 24, pmLoading: false, pmError: '', pmHover: -1,
    nsEnvs: 'Production only', nsImportSel: {},
    nsProvId: '', nsRemoteQ: '', nsImportAcc: '',
    ndOpen: false, ndName: '', ndAcc: 'Bloom & Branch Floral', ndSite: '', ndZone: true, domList: null,
    naOpen: false, naName: '', naMsg: '', billAddrOpen: false, billAddrDraft: {},
    dnsEdit: 0, dnsEN: '', dnsEV: '', dnsETtl: '', dnsESubs: null,
    zoneOpen: false, zoneText: '', nsvOpen: false, nsvText: '', nsCustom: null,
    ctOpen: false, contact: null, ctDraft: {},
    snapFilter: 'Everything', dq: '', domainId: null, domTab: 'dns',
    dnsRecs: null, dnsDirty: false, zoneBusy: '',
    mgHoverIdx: -1, mgHoverX: 0, mgHoverY: 0,
    fwds: null, fwdAlias: '', fwdDest: '', reg: { auto: true, lock: true, priv: true },
    ddOpen: '', ddQ: '', ddCat: '', fStatus: '',
    aq: '', accountId: null, accTab: 'users', accInvites: null, trusted: null,
    invEmail: '', invLevel: 'Full access', billTab: 'invoices', renMonth: '', renSearch: '', renOpen: 0, renHoverIdx: -1, paid: {}, primaryPm: 0, invoiceId: null,
    statG: 'Daily', statR: 'Last 28 days', statShare: 'Off', statPw: '',
    secTab: 'vulns', sigView: 'attention', sigSource: '', sigSearch: '', sigPage: 1, sigOpen: 0, sigDraft: '', threatOpen: '', threatStatus: {}, tNotes: null, noteDraft: '', ckOpen: '', coreGroupOpen: '', coreRunId: '',
    audits: null, audSite: '', audTypes: { Core: true, Plugins: true }, 
    repMode: 'Site', repTarget: '', repRange: 'Last month', repInt: 'Monthly',
    repEmail: '', schedules: null, repSendMsg: '', repPreviewOpen: false, repPreviewHtml: '', repPreviewLoading: false,
    archList: null, archUrl: '', archErr: false,
    setTab: 'branding', brandName: (window.CC_BOOT && window.CC_BOOT.name) || 'Anchor Hosting', sshKeys: null,
    recipeDlgOpen: false, recipeEditId: null, recipeTitle: '', recipeContent: '', recipePublic: false,
    procDlgOpen: false, procDlgName: '', procDlgBody: '',
    defDlgOpen: false, defEmail: '', defTimezone: '', defRecipes: [], defUsers: [],
    provDlgOpen: false, provEditId: null, provName: '', provType: '', provCreds: [],
    schedEditOpen: false, schedEditId: null, schedEditInt: 'Monthly', schedEditEmail: '',
    transferOpen: false, transferPick: null, toasts: [],
    cardDlgOpen: false, cardErr: "", cardSaving: false, chartHoverIdx: -1, chartHoverX: 0, chartHoverY: 0,
    achDlgOpen: false, achName: '', achErr: '', achSaving: false,
    verifyDlgOpen: false, verifyToken: null, verifyByAmounts: false, verifyCode: '', verifyA1: '', verifyA2: '', verifyErr: '', verifySaving: false,
    refDlgOpen: false, refQtys: {}, refAmt: '', refReason: '', refRestock: true, refApiRefund: true, refErr: '', refSaving: false,
    profName: 'Austin Ginder', profEmail: 'austin@anchor.host', tfa: 'off', tfaCode: '', appPw: '', sessions: null,
    tpOpen: false, tpQ: '', termSel: [], cookOpen: false, cookQ: '',
    schedOpen: false, schedDate: '', schedTime: '', schedErr: '', schedBusy: false,
    aaOpen: false, aaTab: 'upload', aaQ: '', aaEQ: '', aaDrag: false,
    shareDlgOpen: false, shareEmail: '', shareErr: '', shareSending: false, shareLoading: false,
    bpPid: 0, bpTab: 'pending', bpDetail: null, bpLoading: false, bpKilling: false,
    bulkOps: window.CC_BOOT ? [] : [
      { command: 'update', completed: 545, failed: 0, total: 1157, percent: 47.1, pid: 3307992, running: true, started_at: 0, elapsed_seconds: 8010, parallel: 16, eta: '2h 30m', elapsed: '2h 13m', target: '', args: '' }
    ],
    jobs: window.CC_BOOT ? [] : [
      { id: 1, label: 'update-wp', target: '3 sites · steer queue', state: 'running', pct: 64 },
      { id: 2, label: 'backup', target: 'cascadecoffeeroasters.com', state: 'running', pct: 31 },
      { id: 3, label: 'quicksave', target: 'bloomandbranch.com', state: 'done', right: '12m ago' },
      { id: 4, label: 'sync-data', target: 'petersonlaw.com', state: 'done', right: '38m ago' }
    ]
  };

  FLEET = window.CC_BOOT ? [] : [
    { id: 'bloom', name: 'bloomandbranch.com', provider: 'Kinsta', account: 'Bloom & Branch Floral', core: '6.8.1', visits: '12,400', storage: '2.1 GB', envs: 'Prod · Staging', updates: 2, vuln: 1, owned: true, theme: 'kadence', backup: 'Direct', labels: [], plugins: { gravityforms: { v: '2.9.1', status: 'active' }, woocommerce: { v: '9.8.2', status: 'active' }, 'wordpress-seo': { v: '25.3', status: 'active' } } },
    { id: 'cascade', name: 'cascadecoffeeroasters.com', provider: 'Kinsta', account: 'Cascade Coffee', core: '6.8.0', visits: '8,900', storage: '4.6 GB', envs: 'Prod', updates: 2, vuln: 0, theme: 'kadence', backup: 'Direct', labels: [], plugins: { woocommerce: { v: '9.9.0', status: 'active' }, jetpack: { v: '14.2', status: 'inactive' } } },
    { id: 'peterson', name: 'petersonlaw.com', provider: 'WP Engine', account: 'Peterson Law', core: '6.8.1', visits: '3,100', storage: '1.2 GB', envs: 'Prod · Staging', updates: 5, vuln: 0, theme: 'astra', backup: 'Local', labels: [], plugins: { gravityforms: { v: '2.9.4', status: 'active' }, 'advanced-custom-fields': { v: '6.3.7', status: 'active' } } },
    { id: 'harbor', name: 'harborlightyoga.com', provider: 'Kinsta', account: 'Harbor Light Yoga', core: '6.8.1', visits: '1,700', storage: '860 MB', envs: 'Prod', updates: 3, vuln: 1, owned: true, theme: 'kadence', backup: 'Direct', labels: [], plugins: { gravityforms: { v: '2.9.1', status: 'active' }, jetpack: { v: '13.9', status: 'active' } } },
    { id: 'midwest', name: 'midwestmakersmarket.com', provider: 'Rocket.net', account: 'Midwest Makers', core: '6.8.1', visits: '5,300', storage: '3.4 GB', envs: 'Prod', updates: 0, vuln: 0, theme: 'generatepress', backup: 'Direct', labels: [], plugins: { 'advanced-custom-fields': { v: '6.7.0', status: 'active' }, 'wordpress-seo': { v: '25.3', status: 'active' } } },
    { id: 'wildflower', name: 'thewildflowerpantry.com', provider: 'Kinsta', account: 'Wildflower Pantry', core: '6.8.1', visits: '2,200', storage: '1.8 GB', envs: 'Prod', updates: 0, vuln: 0, owned: true, theme: 'astra', backup: 'Direct', labels: [], plugins: { jetpack: { v: '14.2', status: 'active' } } },
    { id: 'stonebridge', name: 'stonebridgedental.com', provider: 'GridPane', account: 'Stonebridge Dental', core: '6.7.2', visits: '940', storage: '620 MB', envs: 'Prod', updates: 7, vuln: 0, theme: 'twentytwentythree', backup: 'Off', labels: ['down'], unassigned: true, plugins: { 'query-monitor': { v: '3.19.0', status: 'inactive' } } },
    { id: 'lakeside', name: 'lakesideinn.com', provider: 'Kinsta', account: 'Lakeside Inn', core: '6.8.1', visits: '4,100', storage: '2.9 GB', envs: 'Prod · Staging', updates: 0, vuln: 0, owned: true, theme: 'kadence', backup: 'Direct', labels: ['moved'], plugins: { woocommerce: { v: '9.9.0', status: 'active' }, jetpack: { v: '14.2', status: 'active' } } }
  ];
  PLUGINS = window.CC_BOOT ? [] : [
    { name: 'Gravity Forms', slug: 'gravityforms', v: '2.9.1', latest: '2.9.4', active: true },
    { name: 'WooCommerce', slug: 'woocommerce', v: '9.8.2', latest: '9.9.0', active: true },
    { name: 'Yoast SEO', slug: 'wordpress-seo', v: '25.3', latest: '25.3', active: true },
    { name: 'Kadence Blocks', slug: 'kadence-blocks', v: '3.5.12', latest: '3.5.12', active: true },
    { name: 'WP Rocket', slug: 'wp-rocket', v: '3.18.1', latest: '3.18.1', active: true },
    { name: 'Query Monitor', slug: 'query-monitor', v: '3.19.0', latest: '3.19.0', active: false }
  ];
  THEMES = window.CC_BOOT ? [] : [
    { name: 'Kadence', slug: 'kadence', v: '1.2.14', latest: '1.2.15', active: true },
    { name: 'Twenty Twenty-Five', slug: 'twentytwentyfive', v: '1.2', latest: '1.2', active: false }
  ];
  QUICKSAVES = window.CC_BOOT ? [] : [
    { hash: '8f3c21a', kind: 'Update', desc: 'gravityforms 2.9.1 → 2.9.4', files: '129 files changed', when: 'Today · 9:14 AM', summary: '129 files changed · +59,118 −5,763 · WP 6.8.1 · 2 themes · 6 plugins', more: 122 },
    { hash: 'b2e90d4', kind: 'Scheduled', desc: 'Nightly quicksave — no changes', files: '0 files', when: 'Yesterday · 11:02 PM', summary: '0 files changed · WP 6.8.1 · 2 themes · 6 plugins', more: 0 },
    { hash: '77aa1fe', kind: 'Manual', desc: 'Before homepage redesign', files: '12 files changed', when: 'Jul 12 · 2:31 PM', summary: '12 files changed · +1,842 −960 · WP 6.8.1 · 2 themes · 6 plugins', more: 5 },
    { hash: 'c30d88b', kind: 'Update', desc: 'WordPress core 6.8.0 → 6.8.1', files: '41 files changed', when: 'Jul 10 · 3:00 AM', summary: '41 files changed · +12,406 −11,988 · WP 6.8.0 → 6.8.1', more: 34 }
  ];
  QS_COMPONENTS = window.CC_BOOT ? [] : [
    { kind: 'theme', name: 'Kadence', from: '1.2.14', to: '1.2.14', status: 'active' },
    { kind: 'theme', name: 'Twenty Twenty-Five', from: '1.2', to: '1.2', status: 'inactive' },
    { kind: 'plugin', name: 'CaptainCore Helm', from: '1.0.1', to: '', status: 'active', deleted: true },
    { kind: 'plugin', name: 'Minn Admin', from: '', to: '0.10.0', status: 'active', added: true, viewFile: 'wp-content/plugins/minn-admin/changelog.md' },
    { kind: 'plugin', name: 'Gravity Forms', from: '2.9.1', to: '2.9.4', status: 'active', updated: true, viewFile: 'wp-content/plugins/gravityforms/gravityforms.php' },
    { kind: 'plugin', name: 'WooCommerce', from: '9.8.2', to: '9.8.2', status: 'active' },
    { kind: 'plugin', name: 'Yoast SEO', from: '25.3', to: '25.3', status: 'active' },
    { kind: 'plugin', name: 'advanced-cache.php', from: '', to: '', status: 'dropin' }
  ];
  QS_FILES = window.CC_BOOT ? [] : [
    { path: 'wp-content/plugins/gravityforms/gravityforms.php', st: 'M', add: 2, del: 2, diff: [
      ['ctx', '@@ -15,7 +15,7 @@'],
      ['ctx', '   * Plugin Name: Gravity Forms'],
      ['del', '-  * Version: 2.9.1'],
      ['add', '+  * Version: 2.9.4'],
      ['ctx', '   * Author: Gravity Forms'],
      ['ctx', '@@ -1102,7 +1102,7 @@'],
      ['del', "-  define( 'GF_MIN_WP_VERSION', '6.4' );"],
      ['add', "+  define( 'GF_MIN_WP_VERSION', '6.5' );"]
    ] },
    { path: 'wp-content/plugins/gravityforms/common.php', st: 'M', add: 4, del: 1, diff: [
      ['ctx', '@@ -1042,6 +1042,9 @@'],
      ['add', "+    if ( ! current_user_can( 'edit_posts' ) ) {"],
      ['add', "+        return new WP_Error( 'forbidden', 'Access denied.' );"],
      ['add', '+    }'],
      ['ctx', '     $form = self::get_form( $form_id );'],
      ['ctx', '@@ -2210,7 +2210,7 @@'],
      ['del', "-        $nonce = wp_create_nonce( 'gf_api' );"],
      ['add', "+        $nonce = wp_create_nonce( 'gf_api_v2' );"]
    ] },
    { path: 'wp-content/plugins/gravityforms/js/gravityforms.min.js', st: 'M', add: 1, del: 1, diff: [
      ['ctx', '(minified asset — 1 chunk changed)'],
      ['del', '-var gf_global_version="2.9.1";'],
      ['add', '+var gf_global_version="2.9.4";']
    ] },
    { path: 'wp-content/plugins/minn-admin/changelog.md', st: 'A', add: 341, del: 0, diff: [
      ['ctx', 'new file mode 100644 · @@ -0,0 +1,341 @@'],
      ['add', '+# Changelog'],
      ['add', '+'],
      ['add', '+## v0.10.0 — July 10, 2026'],
      ['add', '+'],
      ['add', '+The surfaces release. One nav item per job, with every capable plugin layered in behind it: Forms, Email Log, Activity Log, Snippets, Redirects and Backups are first-class views with a provider switcher.'],
      ['add', '+'],
      ['add', '+### Added'],
      ['add', '+* Spam settings page showing who filters comment spam.'],
      ['add', '+* Integrations diagnostics on the System page.']
    ] },
    { path: 'wp-content/plugins/minn-admin/assets/js/app.js', st: 'A', add: 1204, del: 0, diff: [
      ['ctx', 'new file — 1,204 lines'],
      ['add', '+(function () {'],
      ['add', '+  const minn = { surfaces: [], providers: new Map() };'],
      ['add', '+  // …'],
      ['add', '+})();']
    ] },
    { path: 'wp-content/plugins/minn-admin/LICENSE', st: 'A', add: 21, del: 0, diff: [
      ['ctx', 'new file mode 100644'],
      ['add', '+GNU GENERAL PUBLIC LICENSE Version 2'],
      ['add', '+Copyright (c) 2026 Minn']
    ] },
    { path: 'wp-content/plugins/captaincore-helm/helm.php', st: 'D', add: 0, del: 812, diff: [
      ['ctx', 'deleted file mode 100644'],
      ['del', '-<?php'],
      ['del', '-/* Plugin Name: CaptainCore Helm */'],
      ['del', '-/* Version: 1.0.1 */']
    ] }
  ];
  BACKUPS = window.CC_BOOT ? [] : [
    { id: 'a81f03c2', when: 'Today · 3:00 AM', size: '2.1 GB', files: '18,442 files' },
    { id: '59be77d1', when: 'Yesterday · 3:00 AM', size: '2.1 GB', files: '18,438 files' },
    { id: '02c1f9ae', when: 'Jul 13 · 3:00 AM', size: '2.0 GB', files: '18,401 files' },
    { id: 'edd04b7c', when: 'Jul 12 · 3:00 AM', size: '2.0 GB', files: '18,394 files' }
  ];
  BK_TREE = window.CC_BOOT ? [] : [
    { p: 'wp-config.php', meta: '3.2 KB', file: true, prev: true, cnt: 1, kb: 3.2 },
    { p: 'mysql.sql', meta: '48 MB · database dump', file: true, cnt: 1, kb: 49152 },
    { p: 'wp-admin/', meta: '1,204 files · 38 MB', dir: true, cnt: 1204, kb: 38912, children: [
      { p: 'wp-admin/about.php', meta: '12 KB', file: true, cnt: 1, kb: 12 },
      { p: 'wp-admin/admin-ajax.php', meta: '4 KB', file: true, cnt: 1, kb: 4 }
    ] },
    { p: 'wp-includes/', meta: '2,488 files · 64 MB', dir: true, cnt: 2488, kb: 65536, children: [] },
    { p: 'wp-content/', meta: '17,939 files · 1.9 GB', dir: true, cnt: 17939, kb: 1992294, children: [
      { p: 'wp-content/uploads/', meta: '12,204 files · 1.4 GB', dir: true, cnt: 12204, kb: 1468006, children: [
        { p: 'wp-content/uploads/2026/07/hero-summer.jpg', meta: '1.2 MB', file: true, cnt: 1, kb: 1228 },
        { p: 'wp-content/uploads/2026/07/menu-july.pdf', meta: '420 KB', file: true, cnt: 1, kb: 420 }
      ] },
      { p: 'wp-content/themes/kadence/', meta: '388 files · 12 MB', dir: true, cnt: 388, kb: 12288, children: [
        { p: 'wp-content/themes/kadence/functions.php', meta: '18 KB', file: true, prev: true, cnt: 1, kb: 18 },
        { p: 'wp-content/themes/kadence/style.css', meta: '6 KB', file: true, prev: true, cnt: 1, kb: 6 }
      ] },
      { p: 'wp-content/plugins/', meta: '4,102 files · 96 MB', dir: true, cnt: 4102, kb: 98304, children: [
        { p: 'wp-content/plugins/gravityforms/', meta: '412 files · 18 MB', dir: true, cnt: 412, kb: 18432, children: [] },
        { p: 'wp-content/plugins/woocommerce/', meta: '2,381 files · 54 MB', dir: true, cnt: 2381, kb: 55296, children: [] }
      ] },
      { p: 'wp-content/cache/', meta: 'omitted — still in the snapshot', omitted: true, dir: true }
    ] }
  ];
  PREVIEWS = window.CC_BOOT ? {} : {
    'wp-config.php': ['<?php', "define( 'DB_NAME', 'wp_bloomandbranch' );", "define( 'DB_USER', 'bloom_db' );", "define( 'DB_PASSWORD', '************' );", "define( 'WP_DEBUG', false );", "define( 'WP_MEMORY_LIMIT', '256M' );", "$table_prefix = 'wp_';"],
    'wp-content/themes/kadence/style.css': ['/*', ' Theme Name: Kadence', ' Version: 1.2.14', '*/', ':root { --global-palette1: #2c3e50; }'],
    'wp-content/themes/kadence/functions.php': ['<?php', "define( 'KADENCE_VERSION', '1.2.14' );", "require_once get_template_directory() . '/inc/init.php';"],
    default: ['(binary file — no inline preview, use Download)']
  };
  WP_USERS = window.CC_BOOT ? [] : [
    { n: 'Sarah Whitfield', e: 'sarah@SITE', role: 'Administrator', last: '2h ago' },
    { n: 'Austin Ginder', e: 'austin@anchor.host', role: 'Administrator', last: '1d ago' },
    { n: 'Maya Chen', e: 'maya@SITE', role: 'Editor', last: '6d ago' }
  ];
  LOGS = window.CC_BOOT ? {} : {
    'error.log': [
      '[16-Jul-2026 09:14:22 UTC] PHP Warning:  Undefined array key "size" in /www/wp-content/plugins/woocommerce/includes/wc-cart-functions.php on line 118',
      '[16-Jul-2026 08:52:10 UTC] PHP Deprecated:  _load_textdomain_just_in_time called incorrectly for domain "kadence".',
      '[16-Jul-2026 07:03:41 UTC] PHP Warning:  Attempt to read property "post_type" on null in /www/wp-includes/post.php on line 1067',
      '[15-Jul-2026 22:18:03 UTC] PHP Fatal error:  Allowed memory size exhausted (tried to allocate 2.6 MB) in /www/wp-includes/class-wpdb.php',
      '[15-Jul-2026 20:44:56 UTC] PHP Warning:  Undefined variable $args in /www/wp-content/themes/kadence/inc/template-tags.php on line 44'
    ],
    'access.log': [
      '203.0.113.4 - - [16/Jul/2026:09:12:01 +0000] "GET / HTTP/2" 200 18442 "-" "Mozilla/5.0"',
      '198.51.100.7 - - [16/Jul/2026:09:11:48 +0000] "POST /wp-cron.php HTTP/2" 200 0 "-" "WordPress/6.8.1"',
      '203.0.113.9 - - [16/Jul/2026:09:11:32 +0000] "GET /shop/ HTTP/2" 200 24810 "-" "Mozilla/5.0"',
      '192.0.2.14 - - [16/Jul/2026:09:10:58 +0000] "GET /wp-login.php HTTP/1.1" 403 146 "-" "python-requests/2.32"'
    ],
    'debug.log': [
      '[16-Jul-2026 09:00:12 UTC] CaptainCore: sync-data completed in 4.2s',
      '[16-Jul-2026 03:00:08 UTC] CaptainCore: restic snapshot a81f03c2 created',
      '[16-Jul-2026 03:00:01 UTC] Cron: captaincore_nightly_quicksave started'
    ]
  };

  SNAPSHOTS = window.CC_BOOT ? [] : [
    { id: 'snap_4c8aa', name: 'db-only-checkout-bug', when: 'Today · 8:02 AM', size: '48 MB', filter: 'Database', expires: '23h' },
    { id: 'snap_9f2e1', name: 'pre-redesign-full', when: 'Jul 12 · 2:12 PM', size: '2.4 GB', filter: 'Everything', expires: 'expired' },
    { id: 'snap_77b03', name: 'uploads-june', when: 'Jun 30 · 4:44 PM', size: '1.4 GB', filter: 'Uploads', expires: 'expired' }
  ];
  DOMAINS = window.CC_BOOT ? [] : [
    { id: 'bloomd', name: 'bloomandbranch.com', account: 'Bloom & Branch Floral', registrar: 'Hover', dns: true, forwarding: true, sending: true, expires: 'Mar 12, 2027', auto: true, owned: true },
    { id: 'harbord', name: 'harborlightyoga.com', account: 'Harbor Light Yoga', registrar: 'Hover', dns: true, forwarding: true, expires: 'Jul 28, 2026', auto: false, warn: true, owned: true },
    { id: 'petersond', name: 'petersonlaw.com', account: 'Peterson Law', registrar: 'Spaceship', dns: true, expires: 'Nov 3, 2026', auto: true },
    { id: 'wildflowerd', name: 'thewildflowerpantry.com', account: 'Wildflower Pantry', registrar: 'Hover', dns: true, expires: 'Feb 9, 2027', auto: true, owned: true },
    { id: 'midwestd', name: 'midwestmakersmarket.com', account: 'Midwest Makers', registrar: 'Spaceship', dns: true, expires: 'Sep 17, 2026', auto: true },
    { id: 'cascaded', name: 'cascadecoffeeroasters.com', account: 'Cascade Coffee', registrar: 'External (GoDaddy)', dns: false, expires: '—', auto: null },
    { id: 'lakesided', name: 'lakesideinn.com', account: 'Lakeside Inn', registrar: 'Hover', dns: true, expires: 'Jan 22, 2027', auto: true, owned: true }
  ];
  DNS_RECS = window.CC_BOOT ? [] : [
    { uid: 1, type: 'A', name: '@', value: '35.223.94.108', ttl: '3600' },
    { uid: 2, type: 'CNAME', name: 'www', value: '@', ttl: '3600' },
    { uid: 3, type: 'MX', name: '@', value: '10 mxa.mailgun.org', ttl: '3600' },
    { uid: 4, type: 'MX', name: '@', value: '10 mxb.mailgun.org', ttl: '3600' },
    { uid: 5, type: 'TXT', name: '@', value: 'v=spf1 include:mailgun.org ~all', ttl: '3600' },
    { uid: 6, type: 'TXT', name: 'krs._domainkey', value: 'k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA4GN…', ttl: '3600' },
    { uid: 7, type: 'CNAME', name: 'email', value: 'mailgun.org', ttl: '3600' }
  ];
  FWDS = window.CC_BOOT ? [] : [
    { uid: 1, alias: 'hello', dest: 'sarah.whitfield@gmail.com', status: 'Verified' },
    { uid: 2, alias: 'orders', dest: 'sarah.whitfield@gmail.com', status: 'Verified' },
    { uid: 3, alias: '*', dest: 'sarah.whitfield@gmail.com', status: 'Catch-all' }
  ];
  MG_RECS = window.CC_BOOT ? [] : [
    { type: 'TXT', host: 'mg', value: 'v=spf1 include:mailgun.org ~all', ok: true },
    { type: 'TXT', host: 'krs._domainkey.mg', value: 'k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA4GN…', ok: true },
    { type: 'CNAME', host: 'email.mg', value: 'mailgun.org', ok: false }
  ];
  MG_EVENTS = window.CC_BOOT ? [] : [
    { t: '9:18 AM', text: 'Delivered · Order receipt #4521 → customer@gmail.com' },
    { t: '8:47 AM', text: 'Delivered · Contact form → sarah@bloomandbranch.com' },
    { t: '7:02 AM', text: 'Opened · July newsletter (214 of 1,180 so far)' },
    { t: 'Yesterday', text: 'Bounced · promo@oldclient.net (mailbox full) — suppressed' }
  ];

  ACCOUNTS = window.CC_BOOT ? [] : [
    { id: 'bloomacc', name: 'Bloom & Branch Floral', users: 3, sites: 2, domains: 1, plan: 'Growth · $68/mo', due: true, owned: true },
    { id: 'petersonacc', name: 'Peterson Law', users: 3, sites: 1, domains: 1, plan: 'Standard · $45/mo' },
    { id: 'cascadeacc', name: 'Cascade Coffee', users: 1, sites: 1, domains: 1, plan: 'Growth · $68/mo' },
    { id: 'harboracc', name: 'Harbor Light Yoga', users: 1, sites: 1, domains: 1, plan: 'Starter · $25/mo', owned: true },
    { id: 'midwestacc', name: 'Midwest Makers', users: 2, sites: 1, domains: 1, plan: 'Standard · $45/mo' },
    { id: 'wildfloweracc', name: 'Wildflower Pantry', users: 1, sites: 1, domains: 1, plan: 'Starter · $25/mo', owned: true },
    { id: 'lakesideacc', name: 'Lakeside Inn', users: 1, sites: 1, domains: 1, plan: 'Growth · $68/mo', owned: true }
  ];
  ACC_USERS = window.CC_BOOT ? [] : [
    { n: 'Sarah Whitfield', e: 'sarah@bloomandbranch.com', level: 'Owner', last: '2h ago' },
    { n: 'Kara Jimenez', e: 'kara@bloomandbranch.com', level: 'Full access', last: '3d ago' },
    { n: 'Devon Price', e: 'devon@studio-partner.com', level: 'Sites only', last: '2w ago' }
  ];
  TRUSTED = window.CC_BOOT ? [] : [
    { uid: 1, where: 'Lancaster, PA · Comcast', ua: 'macOS · Safari', added: 'via login + TFA', last: 'today' },
    { uid: 2, where: 'Philadelphia, PA · Verizon', ua: 'iOS · Safari', added: 'via invoice link', last: 'Jul 8' }
  ];
  ACC_ACTIVITY = window.CC_BOOT ? [] : [
    { t: '2h', text: 'Quicksave created on bloomandbranch.com' },
    { t: '1d', text: 'Kara Jimenez logged in from a trusted location' },
    { t: '3d', text: 'Invoice #4482 issued — $68.00, due Jul 22' },
    { t: 'Jul 10', text: 'bookkeeper@ledgerly.com invited (Domains only)' },
    { t: 'Jul 8', text: 'New location verified for Sarah Whitfield (Philadelphia, PA)' },
    { t: 'Jul 1', text: 'Plan renewed — Growth, $68.00 via Visa ··4242' }
  ];
  INVOICES = window.CC_BOOT ? [] : [
    { id: '#4482', date: 'Jul 1, 2026', amount: '$68.00', items: 'Growth plan · July', due: true },
    { id: '#4391', date: 'Jun 1, 2026', amount: '$68.00', items: 'Growth plan · June' },
    { id: '#4302', date: 'May 1, 2026', amount: '$83.00', items: 'Growth plan + migration · May' },
    { id: '#4218', date: 'Apr 1, 2026', amount: '$68.00', items: 'Growth plan · April' }
  ];
  PAY_METHODS = window.CC_BOOT ? [] : [
    { label: 'Visa ··4242', sub: 'Expires 04/28' },
    { label: 'ACH ··6789', sub: 'Chase · verified via micro-deposits' }
  ];

  // Open a URL that came from stored or remote data. window.open() with a
  // javascript: URL runs in a document that inherits this origin, so the scheme
  // is checked rather than assumed; noopener severs window.opener, which is what
  // would otherwise expose CC_BOOT to the opened document.
  safeOpen(url) {
    const s = String(url || '');
    if (!/^https?:\/\//i.test(s)) return null;
    return window.open(s, '_blank', 'noopener');
  }

  openAccount(id) {
    id = String(id);
    this.setState({ route: 'account', accountId: id, accTab: 'users', paletteOpen: false,
      accInvites: [{ uid: 1, e: 'bookkeeper@ledgerly.com', level: 'Domains only', sent: 'Jul 10' }],
      trusted: this.TRUSTED.map(t => ({ ...t })), invEmail: '', invLevel: 'Full access' });
  }

  // Bulk-target every site of an account in the dock terminal — the legacy
  // console's bulk-selection shortcut. Preselects EVERY environment of every
  // account site (production + staging) as the terminal target set and opens
  // the dock; the @ picker shows (and can refine) the selection.
  openAccountTerminal(accountId, accountName) {
    const ids = [];
    let sites = 0;
    this.FLEET.forEach(f => {
      const match = String(f.accountId || '') === String(accountId) || (!!accountName && f.account === accountName);
      if (!match) return;
      const before = ids.length;
      (f.environmentsRaw || []).forEach(e => { if (e && e.environment_id) ids.push(String(e.environment_id)); });
      if (ids.length > before) sites++;
    });
    if (!ids.length) { this.toast('No sites with environments found for ' + (accountName || 'this account'), { kind: 'info' }); return; }
    this.setState({ dockOpen: true, termSel: ids, tpOpen: false, cookOpen: false });
    this.toast('Terminal targeting ' + ids.length + ' environment' + (ids.length === 1 ? '' : 's') + ' across ' + sites + ' site' + (sites === 1 ? '' : 's') + ' · ' + accountName, { kind: 'success' });
  }

  // ── Nearest-datacenter picker (New site › Datacenter) ─────────
  // The customer's location, not the operator's, decides the region — so no
  // geolocation: the operator types the customer's city/address, Photon
  // (komoot's keyless OSM geocoder — Nominatim itself denies browser traffic)
  // resolves it, and the datacenters rank by great-circle distance with the
  // nearest auto-selected. Search fires on Enter / the Search button only.
  dcpGeocode() {
    const q = (this.state.dcpQ || '').trim();
    if (q.length < 3 || this.state.dcpBusy) return;
    const token = this._dcpToken = (this._dcpToken || 0) + 1;
    this.setState({ dcpBusy: true, dcpErr: '' });
    fetch('https://photon.komoot.io/api/?limit=6&lang=en&q=' + encodeURIComponent(q))
      .then(r => r.json())
      .then(res => {
        if (token !== this._dcpToken) return;
        this._dcpResults = ((res && res.features) || [])
          .filter(f => f && f.geometry && Array.isArray(f.geometry.coordinates))
          .map(f => {
            const p = f.properties || {};
            const parts = [p.name, p.city, p.state, p.country].filter(Boolean)
              .filter((v, i, a) => a.indexOf(v) === i);
            return { label: parts.join(', ') || q, lat: +f.geometry.coordinates[1], lng: +f.geometry.coordinates[0] };
          });
        this.setState({ dcpBusy: false, dcpErr: this._dcpResults.length ? '' : 'No places matched that search.' });
      })
      .catch(() => { if (token === this._dcpToken) this.setState({ dcpBusy: false, dcpErr: 'Place search failed — try again.' }); });
  }

  dcpPick(place) {
    const toRad = d => d * Math.PI / 180;
    // Kinsta's datacenters, or our server locations when Hosted by says so.
    this._dcpRanked = (this._nsSpots || NS_DATACENTERS).map(d => {
      const sLat = Math.sin(toRad(d.lat - place.lat) / 2), sLng = Math.sin(toRad(d.lng - place.lng) / 2);
      const a = sLat * sLat + Math.cos(toRad(place.lat)) * Math.cos(toRad(d.lat)) * sLng * sLng;
      return { ...d, miles: Math.round(2 * 3959 * Math.asin(Math.sqrt(a))) };
    }).sort((x, y) => x.miles - y.miles);
    this._dcpResults = null;
    this._dcpPoint = place; // the globe draws it with an arc to the pick
    // Nearest wins immediately; the ranked list stays up for overriding.
    const nearest = this._dcpRanked[0];
    this.setState(Object.assign({ dcpPlace: place.label, nsDcGroup: '', dcpQ: '' }, nearest.loc ? { nsLoc: nearest.title, nsServerId: '' } : { nsDc: nearest.title }));
  }

  // Target a set of sites-list rows in the dock terminal — the sites-list
  // counterpart to openAccountTerminal (filter the fleet down, then run
  // across the matches). Selection is site-level, so each row resolves to its
  // Production environment (first environment fallback), matching the
  // bulk-tools convention; the @ picker shows (and can refine) the selection.
  openSitesTerminal(rows, label) {
    const ids = [];
    (rows || []).forEach(f => {
      const envs = f.environmentsRaw || [];
      const prod = envs.find(e => e && (e.environment || 'Production') === 'Production') || envs[0];
      if (prod && prod.environment_id) ids.push(String(prod.environment_id));
    });
    if (!ids.length) { this.toast('No environments resolved for ' + (label || 'these sites'), { kind: 'info' }); return; }
    this.setState({ dockOpen: true, termSel: ids, tpOpen: false, cookOpen: false });
    this.toast('Terminal targeting ' + ids.length + ' production environment' + (ids.length === 1 ? '' : 's') + (label ? ' · ' + label : ''), { kind: 'success' });
  }

  computeAccounts(s, isOp) {
    const list = isOp ? this.ACCOUNTS : this.ACCOUNTS.filter(a => a.owned);
    const nq = s.aq.trim().toLowerCase();
    // Billing status is operator-only — invoice state of accounts a customer
    // merely belongs to is owner material (the server also strips
    // outstanding_invoices for non-owners).
    const ACC_COLS = [
      { label: 'Account', k: 'name', val: a => (a.name || '').toLowerCase() },
      { label: 'Users', k: 'users', val: a => Number(a.users) || 0 },
      { label: 'Sites', k: 'sites', val: a => Number(a.sites) || 0 },
      { label: 'Domains', k: 'domains', val: a => Number(a.domains) || 0 },
      { label: 'Plan', k: 'plan', val: a => a.plan || '' },
      ...(isOp ? [{ label: 'Billing', k: 'due', val: a => a.due ? 0 : 1 }] : [])
    ];
    const filtered = this.sortRows('accSort', ACC_COLS, list.filter(a => !nq || a.name.toLowerCase().includes(nq)));
    // Pagination (same as Sites/Domains).
    const PAGE = this.pageSize();
    const totalPages = Math.max(1, Math.ceil(filtered.length / PAGE));
    const pageNum = Math.min(Math.max(1, s.accPage || 1), totalPages);
    const pageRows = filtered.slice((pageNum - 1) * PAGE, (pageNum - 1) * PAGE + PAGE);
    // Shimmer rows while hydrating (same gate as sitesSkel).
    const accSkel = !!window.CC_BOOT && !this._hydrated;
    const accLabel = accSkel ? 'Loading accounts…' : filtered.length + ' accounts';
    return {
      accSkelRows: accSkel ? Array.from({ length: 6 }, () => ({})) : [],
      accCount: accLabel,
      ...(s.route === 'accounts' ? { screenSub: accLabel, screenSubDisplay: 'inline-block' } : {}),
      ...this.pagerVals('acc', 'accPage', filtered.length, pageNum, totalPages, 'accounts'),
      aq: s.aq, onAq: e => this.setState({ aq: e.target.value, accPage: 1 }),
      accGrid: isOp ? '2fr 0.6fr 0.6fr 0.7fr 1.3fr 1fr' : '2fr 0.6fr 0.6fr 0.7fr 1.3fr',
      accShowBill: isOp,
      accCols: this.mkSortCols('accSort', ACC_COLS),
      accRows: pageRows.map(a => ({ ...a,
        billLabel: a.due ? 'Invoice due' : 'Current',
        billFg: a.due ? 'var(--warn)' : 'var(--ink-dim)',
        open: () => this.openAccount(a.id),
        ctx: (e) => this.openCtxMenu(e, [
          { label: 'Open account', act: () => this.openAccount(a.id) },
          { label: 'Open sites in terminal', act: () => this.openAccountTerminal(a.id, a.name) },
          { label: 'Copy account name', act: () => this.ctxCopy(a.name, 'account name') }
        ]) })),
      // Creating accounts is operator-only (POST /accounts/ is admin-gated
      // server-side); customers get accounts via invites or site requests.
      accNewShow: isOp,
      // Live-chat banner under the list — the landing spot of Home's "Get
      // help" card. Customers only: Intercom ships only on customer sessions
      // (core.php), where window.Intercom exists from page load (the loader
      // stub queues calls until the widget lands).
      // CaptainCore Chat replaces Intercom when it is enabled for the customer.
      accChatShow: !isOp && (!!this._chat || !!window.Intercom),
      accChatOpen: () => { if (this._chat) { this.setState({ chatWidgetOpen: true }); return; } try { window.Intercom('show'); } catch (e) {} },
      naOpen: s.naOpen, naName: s.naName, naMsg: s.naMsg, naHasMsg: !!s.naMsg,
      openNewAccount: () => this.setState({ naOpen: true, naName: '', naMsg: '' }),
      closeNa: () => this.setState({ naOpen: false }),
      onNaName: e => this.setState({ naName: e.target.value, naMsg: '' }),
      createAccount: () => this.createAccountReal()
    };
  }

  computeAccount(s) {
    const acc = this.ACCOUNTS.find(a => a.id === s.accountId) || this.ACCOUNTS[0]
      || { id: '', name: '', users: 0, sites: 0, domains: 0, plan: '', owned: true, due: false };
    const tabs = [['users', 'Users & access'], ['sites', 'Sites'], ['domains', 'Domains'], ['invoices', 'Invoices'], ['plan', 'Plan'], ['activity', 'Activity']].map(([id, label]) => ({ label,
      fg: s.accTab === id ? 'var(--ink)' : 'var(--ink-dim)',
      bg: s.accTab === id ? 'var(--panel-2)' : 'transparent',
      go: () => this.setState({ accTab: id }) }));
    const healthOf = x => this.siteHealthOf(x);
    return {
      accName: acc.name,
      accCanRename: true, accRenaming: false, accNotRenaming: true,
      accStartRename: () => {}, accRenameRef: () => {}, onAccRename: () => {},
      accRenameKey: () => {}, accRenameCancel: () => {}, accRenameSave: () => {},
      accMeta: acc.plan + ' · ' + acc.users + ' users · ' + acc.sites + ' sites · ' + acc.domains + ' domain' + (acc.domains > 1 ? 's' : ''),
      accBack: () => this.setState({ route: 'accounts' }),
      accTabs: tabs, accFound: true,
      accTabUsers: s.accTab === 'users', accTabSites: s.accTab === 'sites', accTabDomains: s.accTab === 'domains',
      accTabPlan: s.accTab === 'plan', accTabActivity: s.accTab === 'activity',
      accTabDefaults: s.accTab === 'defaults', accDefRows: [], openAccDefaults: () => {},
      accTabInvoices: s.accTab === 'invoices', accInvoicesEmpty: false,
      accInvoiceRows: this.INVOICES.map(iv => ({ id: iv.id, name: (this.ACC_USERS[0] || {}).n || '', date: iv.date,
        amount: iv.amount, status: iv.due ? 'Pending payment' : 'Completed',
        stBg: iv.due ? 'var(--warn-soft)' : 'var(--ok-soft)', view: () => {}, pdf: () => {} })),
      accShowTransfer: true, accShowTrusted: true, accShowCancel: true,
      accShowDelete: true, accDelete: () => {},
      transferOpen: false, openTransfer: () => {}, closeTransfer: () => {}, transferEmpty: false,
      transferBtnBg: 'var(--ink-dim)', transferCandidates: [], confirmTransfer: () => {},
      accUsers: this.ACC_USERS.map(u => ({ ...u,
        init: u.n.split(' ').map(w => w[0]).join('').slice(0, 2).toUpperCase(),
        lvlBg: u.level === 'Owner' ? 'var(--brand-soft)' : 'var(--panel-2)',
        lvlFg: u.level === 'Owner' ? 'var(--brand-ink)' : 'var(--ink-dim)',
        canSwitch: true, removable: true,
        switchTo: () => this.runJob('switch-to', u.e + ' (reason + duration logged)'),
        remove: () => this.runJob('remove-user', u.e + ' from ' + acc.name) })),
      accInvites: (s.accInvites || []).map(iv => ({ ...iv,
        mark: s.copied === 'inv' + iv.uid ? 'Copied ✓' : 'Copy link',
        copyLink: () => { try { navigator.clipboard.writeText('https://anchor.host/invite/' + iv.uid + '?key=…'); } catch (e) {}
          this.setState({ copied: 'inv' + iv.uid }); clearTimeout(this._ct); this._ct = setTimeout(() => this.setState({ copied: '' }), 1400); },
        del: () => this.setState(st => ({ accInvites: st.accInvites.filter(x => x.uid !== iv.uid) })) })),
      invEmail: s.invEmail, onInvEmail: e => this.setState({ invEmail: e.target.value }),
      invLevel: s.invLevel,
      ddInvOpen: s.ddOpen === 'inv',
      ddToggleInv: () => this.setState(st => ({ ddOpen: st.ddOpen === 'inv' ? '' : 'inv', ddQ: '' })),
      ddInvOpts: this.ddOpts(['Full access', 'Sites only', 'Domains only'], s.invLevel, 'invLevel'),
      sendInvite: () => { const e = this.state.invEmail.trim(); if (!e) return;
        this.setState(st => ({ accInvites: [...st.accInvites, { uid: Date.now(), e, level: st.invLevel, sent: 'just now' }], invEmail: '' })); },
      trusted: (s.trusted || []).map(td => ({ ...td,
        revoke: () => this.setState(st => ({ trusted: st.trusted.filter(x => x.uid !== td.uid) })) })),
      accTermOpen: () => this.openAccountTerminal(acc.id, acc.name),
      accSites: this.FLEET.filter(x => x.account === acc.name).map(x => { const [health, dot] = healthOf(x);
        return { ...x, health, dot, open: () => this.openSite(x.id), ctx: (e) => this.openCtxMenu(e, this.siteCtxEntries(x)) }; }),
      accDomains: this.DOMAINS.filter(d => d.account === acc.name).map(d => ({ ...d,
        expFg: d.warn ? 'var(--bad)' : 'var(--ink-dim)', open: () => this.openDomain(d.id) })),
      planUsage: [
        { k: 'Sites', used: acc.sites + ' of 3', pct: Math.round(acc.sites / 3 * 100) },
        { k: 'Storage', used: '3.9 of 10 GB', pct: 39 },
        { k: 'Visits / mo', used: '14.1k of 50k', pct: 28 }
      ].map(u => ({ ...u, fill: u.pct >= 80 ? 'var(--warn)' : 'var(--brand)' })),
      planRows: [
        { k: 'Plan', v: acc.plan }, { k: 'Interval', v: 'Monthly' }, { k: 'Next renewal', v: 'Aug 1, 2026' },
        { k: 'Auto-pay', v: 'On · Visa ··4242' }, { k: 'Addons', v: 'Priority support +$10/mo' }, { k: 'Credits', v: '−$15.00' }
      ],
      planRequest: () => this.runJob('plan-request', acc.name + ' — change request sent'),
      planInactive: false, planInactiveText: '', planEditLabel: 'Edit plan',
      // Edit plan is a live-data (operator) feature — inert in the DC editor,
      // realAccountVals overrides with the working implementation.
      accShowEditPlan: true, openEditPlan: () => {}, epOpen: false,
      epRenewalA: true, epRenewalB: false, epRenewalClearShow: false, epRenewalNone: false, epRenewalClear: () => {},
      epRenewalLabel: 'Pick a date', epRenewalLabelFg: 'var(--ink-dim)', epCalOpen: false, epCalToggle: () => {},
      accActivity: this.ACC_ACTIVITY,
      ...(this._hydrated ? this.realAccountVals(s) : {})
    };
  }

  computeBilling(s) {
    const isOp = ((window.CC_BOOT && window.CC_BOOT.dcRole) || this.props.role || 'operator') === 'operator';
    const tabs = [['invoices', 'Invoices'], ['methods', 'Payment methods'], ['address', 'Billing address'],
      ...(isOp ? [['renewals', 'Renewals']] : [])].map(([id, label]) => ({ label,
      fg: s.billTab === id ? 'var(--ink)' : 'var(--ink-dim)',
      bg: s.billTab === id ? 'var(--panel-2)' : 'transparent',
      go: () => this.setState({ billTab: id }) }));
    return {
      billTabs: tabs,
      // Shimmer invoice rows pre-hydration; realBillingVals overrides while its
      // own fetch is in flight and clears once billing data lands.
      billSkelRows: (!!window.CC_BOOT && !this._hydrated) ? Array.from({ length: 4 }, () => ({})) : [],
      billTabInv: s.billTab === 'invoices', billTabPm: s.billTab === 'methods', billTabAddr: s.billTab === 'address',
      invoices: this.INVOICES.map(iv => { const paid = !iv.due || s.paid[iv.id];
        return { ...iv,
          status: !iv.due ? 'Paid' : s.paid[iv.id] ? 'Paid · just now' : 'Due Jul 22',
          stBg: paid ? 'var(--ok-soft)' : 'var(--warn-soft)', stFg: 'var(--ink)',
          canPay: iv.due && !s.paid[iv.id],
          pdf: () => {},
          view: () => this.openInvoice(iv.id),
          pay: () => this.setState(st => ({ paid: { ...st.paid, [iv.id]: true } })) }; }),
      ...(this.computeInvoice ? this.computeInvoice(s) : {}),
      payMethods: this.PAY_METHODS.map((pm, i) => ({ ...pm,
        isPrimary: s.primaryPm === i, canPrimary: s.primaryPm !== i, needsVerify: false, verify: () => {},
        setPrimary: () => this.setState({ primaryPm: i }), remove: () => {} })),
      billShowAdd: true, billShowAch: false, billNotice: false, billNoticeText: '',
      addPaymentMethod: () => {}, addBankAch: () => {}, cardDlgOpen: false, cardErr: '', cardSaving: false, closeAddCard: () => {}, submitCard: () => {},
      cardDlgTitle: 'Add card', cardSubmitLabel: 'Add card',
      // Billing details block inside the card dialog (billing.js owns the live
      // version) — a card cannot be added without a complete address.
      cardAddrForm: false, cardAddrDone: true, cardAddrEdit: () => {},
      cardAddrL1: 'Sarah Whitfield · Bloom & Branch LLC', cardAddrL2: '412 Larkspur Lane',
      cardAddrL3: 'Lancaster, PA 17601 · United States', cardAddrL4: 'sarah@bloomandbranch.com',
      cardAddrTop: [], cardAddrBottom: [],
      cardHasCountries: true, cardNoCountries: false, cardCountryLabel: 'United States (US)', cardCountryBd: 'var(--rule)',
      ddCardCountryOpen: false, ddToggleCardCountry: () => {}, ddCardCountryOpts: [],
      cardCountryText: '', onCardCountry: () => {},
      cardHasStates: true, cardNoStates: false, cardStateLabel: 'Pennsylvania', cardStateBd: 'var(--rule)',
      ddCardStateOpen: false, ddToggleCardState: () => {}, ddCardStateOpts: [],
      cardStateText: '', onCardState: () => {},
      billAddrMissing: false, billAddrMissingText: '',
      achDlgOpen: false, achName: '', achErr: '', onAchName: () => {}, closeAddAch: () => {}, submitAch: () => {},
      verifyDlgOpen: false, verifyByAmounts: false, verifyByCode: true, verifyCode: '', verifyA1: '', verifyA2: '', verifyErr: '', onVerifyCode: () => {}, onVerifyA1: () => {}, onVerifyA2: () => {}, closeVerifyAch: () => {}, submitVerifyAch: () => {},
      addrL1: 'Sarah Whitfield · Bloom & Branch LLC', addrL2: '412 Larkspur Lane',
      addrL3: 'Lancaster, PA 17601 · United States', addrL4: 'sarah@bloomandbranch.com',
      billAddrOpen: false, openBillAddr: () => {}, closeBillAddr: () => {}, billAddrFields: [], saveBillAddr: () => {},
      billTabRen: isOp && s.billTab === 'renewals', renLoading: true, renErr: false, renErrText: '', renReady: false, renTiles: [], renSkipShow: false, renSkipText: '',
      renBars: [], renLeave: () => {}, renTipShow: false, renTipLeft: 0, renTipTop: 0, renTipMonth: '', renTipValue: '',
      renMonthTitle: '', renMonthSub: '', renMonthRows: [], renMonthEmpty: false, renSearch: '', onRenSearch: () => {},
      renSubCount: '', renSubRows: [], renRefresh: () => {},
      ...(this._hydrated ? this.realBillingVals(s) : {}),
      ...(this._hydrated && isOp ? this.realRenewalVals(s) : {})
    };
  }

  THREATS = window.CC_BOOT ? [] : [
    { id: 't1', sev: 'High', name: 'Gravity Forms ≤ 2.9.3 — auth bypass', cve: 'CVE-2026-3181', patch: true, status: 'New',
      sites: ['bloomandbranch.com', 'harborlightyoga.com', 'petersonlaw.com', 'cascadecoffeeroasters.com', 'lakesideinn.com'],
      findings: 'Authentication bypass in the form-submission REST endpoint allows unauthenticated entry creation. Fixed upstream in 2.9.4.',
      rec: 'Update to 2.9.4 or apply the vendor patch. Exploitation observed in the wild.' },
    { id: 't2', sev: 'Medium', name: 'WooCommerce 9.8.x — order note XSS', cve: 'CVE-2026-2907', patch: false, status: 'Investigating',
      sites: ['bloomandbranch.com', 'cascadecoffeeroasters.com'],
      findings: 'Stored XSS via customer order notes rendered unescaped in wp-admin.',
      rec: 'Update to 9.9.0.' },
    { id: 't3', sev: 'Low', name: 'Query Monitor — info disclosure', cve: '—', patch: false, status: 'Resolved',
      sites: ['stonebridgedental.com'],
      findings: 'Debug output visible to logged-in subscriber-role users.',
      rec: 'Keep deactivated on production.' }
  ];
  T_NOTES_INIT = window.CC_BOOT ? {} : { t1: [{ who: 'Austin', when: 'Jul 9', text: 'Vendor patch confirmed working on staging.' }] };
  CORE_FAILS = window.CC_BOOT ? [] : [
    { id: 'cf1', site: 'stonebridgedental.com', mod: 2, extra: 1,
      files: ['wp-includes/pluggable.php — modified', 'wp-admin/index.php — modified', 'wp-content/db-error.php — extra (not in 6.7.2 manifest)'] }
  ];
  PLUG_FAILS = window.CC_BOOT ? [] : [
    { id: 'pf1', site: 'midwestmakersmarket.com', slug: 'wordpress-seo', chips: ['admin/class-admin.php ~', 'inc/options.php ~'],
      diff: [['ctx', '@@ admin/class-admin.php vs wordpress.org 25.3 @@'], ['del', '-        echo $notice;'], ['add', '+        echo base64_decode( $opt[\'x\'] ); // injected']] }
  ];
  AUDITS_INIT = window.CC_BOOT ? [] : [
    { id: 'a1', site: 'bloomandbranch.com', env: 'Production', types: 'Full audit', status: 'Published', when: 'Jul 8', findings: '2 medium · 5 low', pub: true },
    { id: 'a2', site: 'petersonlaw.com', env: 'Production', types: 'Plugins + Themes', status: 'Complete', when: 'Jul 11', findings: '1 high · 3 low', pub: false },
    { id: 'a3', site: 'stonebridgedental.com', env: 'Production', types: 'Core checksums', status: 'Running', when: 'today', findings: '—', running: true }
  ];
  SCHED_INIT = window.CC_BOOT ? [] : [
    { id: 's1', target: 'Bloom & Branch Floral', interval: 'Monthly', next: 'Aug 1', recipients: '2' },
    { id: 's2', target: 'Peterson Law', interval: 'Quarterly', next: 'Oct 1', recipients: '1' }
  ];
  ARCH_INIT = window.CC_BOOT ? [] : [
    { id: 'ar1', name: 'oldclientsite-migration.zip', size: '1.8 GB', mod: 'Jul 2, 2026' },
    { id: 'ar2', name: 'legacy-multisite-export.zip', size: '6.2 GB', mod: 'May 18, 2026' },
    { id: 'ar3', name: 'photography-portfolio.zip', size: '940 MB', mod: 'Mar 30, 2026' }
  ];
  KEYS_INIT = window.CC_BOOT ? [] : [{ id: 'k1', name: 'Fleet key', fp: 'MD5:c0:b7:91:f5:97:59:91:4b:cb:93:ae:fa:8a:3b:f4:58', primary: true }];
  TIMELINE_INIT = window.CC_BOOT ? [] : [
    { uid: 1, text: 'Install Elementor Pro', who: 'Austin Ginder', when: 'Apr 9, 2026 · 4:32 PM' },
    { uid: 2, text: 'Security update: updated gravityforms to 2.9.31', who: 'Austin Ginder', when: 'Apr 5, 2026 · 8:24 AM' },
    { uid: 3, text: 'Restored website from restic snapshot', who: 'Austin Ginder', when: 'Mar 2, 2026 · 6:55 AM' },
    { uid: 4, text: 'Reset file permissions', who: 'Austin Ginder', when: 'Mar 1, 2026 · 12:38 AM' },
    { uid: 5, text: 'Updated A records for new Kinsta Cloudflare integration', who: 'Austin Ginder', when: 'Apr 6, 2021 · 2:50 PM' }
  ];
  SHARED_INIT = window.CC_BOOT ? [] : [
    { uid: 1, name: 'Bloom & Branch Floral', people: 3, level: 'Owner account', accId: 'bloomacc', owner: true },
    { uid: 2, name: 'Studio Partner LLC', people: 1, level: 'Sites only', accId: null }
  ];
  SESS_INIT = window.CC_BOOT ? [] : [
    { id: 'se1', where: 'Lancaster, PA', ua: 'macOS · Safari', last: 'active now', current: true },
    { id: 'se2', where: 'Philadelphia, PA', ua: 'iOS · Safari', last: 'Jul 8' }
  ];

  computeSecurity(s) {
    const tabs = [['vulns', 'Vulnerabilities'], ['signals', 'Signals'], ['checksums', 'Checksums'], ['coverage', 'Coverage'], ['core', 'Core']].map(([id, label]) => ({ label,
      fg: s.secTab === id ? 'var(--ink)' : 'var(--ink-dim)',
      bg: s.secTab === id ? 'var(--panel-2)' : 'transparent',
      go: () => this.setState({ secTab: id }) }));
    const sevStyle = { High: ['var(--bad-soft)', 'var(--bad)'], Medium: ['var(--warn-soft)', 'var(--ink)'], Low: ['var(--panel-2)', 'var(--ink-dim)'] };
    const stBg = { New: 'var(--bad-soft)', Investigating: 'var(--warn-soft)', Resolved: 'var(--ok-soft)' };
    const notes = s.tNotes || this.T_NOTES_INIT;
    const threats = this.THREATS.map(t => { const status = s.threatStatus[t.id] || t.status; return { ...t, status,
      sevBg: sevStyle[t.sev][0], sevFg: sevStyle[t.sev][1],
      stBg: stBg[status] || 'var(--panel-2)',
      siteCount: t.sites.length,
      open: s.threatOpen === t.id,
      toggle: () => this.setState(st => ({ threatOpen: st.threatOpen === t.id ? '' : t.id, noteDraft: '' })),
      siteRows: t.sites.map(name => { const f = this.FLEET.find(x => x.name === name);
        return { name, go: () => f && this.openSite(f.id) }; }),
      notes: notes[t.id] || [],
      addNote: () => { const txt = this.state.noteDraft.trim(); if (!txt) return;
        this.setState(st => { const cur = st.tNotes || this.T_NOTES_INIT;
          return { tNotes: { ...cur, [t.id]: [...(cur[t.id] || []), { who: 'Austin', when: 'just now', text: txt }] }, noteDraft: '' }; }); },
      openTerm: () => this.setState({ dockOpen: true }),
      getPatch: () => this.runJob('patch-download', t.cve),
      markInv: () => this.setState(st => ({ threatStatus: { ...st.threatStatus, [t.id]: 'Investigating' } })),
      markRes: () => { this.setState(st => ({ threatStatus: { ...st.threatStatus, [t.id]: 'Resolved' } }));
        this.runJob('threat-resolve', t.cve + ' — process log on ' + t.sites.length + ' sites'); } }; });
    return {
      secTabs: tabs, secTabVulns: s.secTab === 'vulns', secTabCk: s.secTab === 'checksums', secTabCov: s.secTab === 'coverage', secTabCore: s.secTab === 'core',
      threats, noteDraft: s.noteDraft, onNoteDraft: e => this.setState({ noteDraft: e.target.value }),
      coreFails: this.CORE_FAILS.map(c => ({ ...c, open: s.ckOpen === c.id,
        files: c.files.map(p => ({ p })),
        toggle: () => this.setState(st => ({ ckOpen: st.ckOpen === c.id ? '' : c.id })),
        sshMark: s.copied === 'ssh' + c.id ? 'Copied ✓' : 'Copy SSH',
        copySSH: (e) => { e.stopPropagation(); try { navigator.clipboard.writeText('ssh ' + c.site.split('.')[0] + '@35.223.94.108'); } catch (err) {}
          this.setState({ copied: 'ssh' + c.id }); clearTimeout(this._ct); this._ct = setTimeout(() => this.setState({ copied: '' }), 1400); },
        repair: (e) => { e.stopPropagation(); this.runJob('checksum-repair', c.site); } })),
      plugFails: this.PLUG_FAILS.map(c => ({ ...c, open: s.ckOpen === c.id,
        chips: c.chips.map(f => ({ f })),
        toggle: () => this.setState(st => ({ ckOpen: st.ckOpen === c.id ? '' : c.id })),
        diff: c.diff.map(([kind, text]) => ({ text,
          fg: kind === 'add' ? 'var(--ok)' : kind === 'del' ? 'var(--bad)' : 'var(--ink-dim)',
          bg: kind === 'add' ? 'var(--ok-soft)' : kind === 'del' ? 'var(--bad-soft)' : 'transparent' })) })),
      // Coverage tiles/bars are design samples: never shown on a booted
      // dashboard, where covSkelRows shimmer until the security payload lands.
      covSkelRows: (!!window.CC_BOOT && !this._hydrated) ? Array.from({ length: 4 }, () => ({})) : [],
      covTiles: window.CC_BOOT ? [] : [
        { k: 'Fleet coverage', v: '87%', fg: 'var(--ink)' },
        { k: 'With fresh hashes', v: '92%', fg: 'var(--ink)' },
        { k: 'Vulns scanned', v: '128 / 128', fg: 'var(--ink)' },
        { k: 'Audits < 30d old', v: '74%', fg: 'var(--warn)' }
      ],
      covBars: window.CC_BOOT ? [] : [['Core', 100], ['Plugins', 89], ['Themes', 81], ['Must-use / dropins', 64]].map(([k, pct]) => ({ k, pct,
        fill: pct >= 80 ? 'var(--ok)' : pct >= 50 ? 'var(--warn)' : 'var(--bad)' })),
      queueStale: () => this.runJob('audit-queue', '9 stale sites'),
      steerQueue: () => { this.runJob('drift --steer --force', '14 sites · updates before audit'); this.setState({ dockOpen: true }); },
      coreTiles: window.CC_BOOT ? [] : [
        { k: 'Sites', v: '4,160', fg: 'var(--ink)' },
        { k: 'Passed', v: '3,938', fg: 'var(--ink)' },
        { k: 'Failed', v: '209', fg: 'var(--bad)' },
        { k: 'Version', v: '7.2-alpha', fg: 'var(--ink)' }
      ],
      coreMeta: window.CC_BOOT ? '' : 'next resolved to 7.2-alpha · 31m 34s',
      coreGroups: window.CC_BOOT ? [] : [
        { key: 'render', label: 'Render', n: '109', fg: 'var(--warn)', bg: 'var(--warn-soft)', open: false, toggle: () => {}, sites: [], sitesShow: false },
        { key: 'boot', label: 'Boot', n: '42', fg: 'var(--bad)', bg: 'var(--bad-soft)', open: false, toggle: () => {}, sites: [], sitesShow: false }
      ],
      coreEmpty: !!window.CC_BOOT, coreEmptyText: window.CC_BOOT ? 'Loading core probe runs…' : '',
      coreHasRun: !window.CC_BOOT, coreRunPickerShow: false, coreRunLabel: '', ddCoreOpen: false, ddToggleCore: () => {}, ddCoreOpts: [],
      // Shimmer threat rows pre-hydration; realSecurityVals overrides while its
      // own fetch is in flight and clears once security data lands.
      secSkelRows: (!!window.CC_BOOT && !this._hydrated) ? Array.from({ length: 4 }, () => ({})) : [],
      secLoading: false, secEmpty: false, secEmptyText: '', ckEmptyCore: false, ckEmptyPlug: false,
      covShowActions: true, covNote: '',
      ...(this._hydrated ? this.realSecurityVals(s) : {}),
      secTabSig: s.secTab === 'signals', sigViews: [], sigSources: [], sigRows: [], sigSkelRows: [], sigEmpty: false, sigEmptyText: '',
      sigSearchDraft: '', onSigSearch: () => {}, sigDraft: '', onSigDraft: () => {}, sigEmailsLabel: '', sigEmailsTitle: '', sigToggleEmails: () => {},
      sigPagerShow: false, sigPagerText: '', sigPrevFg: '', sigNextFg: '', sigPrev: () => {}, sigNext: () => {},
      ...(window.CC_BOOT ? this.realCoreRunVals(s) : {}),
      ...(window.CC_BOOT ? this.realSignalVals(s) : {})
    };
  }

  computeAudits(s) {
    const audits = s.audits || this.AUDITS_INIT;
    const stBg = { Published: 'var(--ok-soft)', Complete: 'var(--brand-soft)', Running: 'var(--warn-soft)', Queued: 'var(--panel-2)' };
    return {
      audSite: s.audSite || 'Select a site…',
      ddAudOpen: s.ddOpen === 'aud',
      ddToggleAud: () => this.setState(st => ({ ddOpen: st.ddOpen === 'aud' ? '' : 'aud', ddQ: '' })),
      ddAudOpts: this.ddOpts(this.FLEET.map(f => f.name), s.audSite, 'audSite'),
      audTypeChips: ['Core', 'Plugins', 'Themes', 'Users', 'Config', 'Malware'].map(label => { const on = !!s.audTypes[label];
        return { label,
          bg: on ? 'var(--brand-soft)' : 'var(--paper)', fg: on ? 'var(--brand-ink)' : 'var(--ink-dim)', bd: on ? 'var(--brand)' : 'var(--rule)',
          go: () => this.setState(st => ({ audTypes: { ...st.audTypes, [label]: !st.audTypes[label] } })) }; }),
      requestAudit: () => { const types = Object.keys(this.state.audTypes).filter(k => this.state.audTypes[k]);
        if (!types.length) return;
        this.setState(st => ({ audits: [{ id: 'a' + Date.now(), site: st.audSite, env: 'Production', types: types.join(' + '), status: 'Queued', when: 'just now', findings: '—', queued: true }, ...(st.audits || this.AUDITS_INIT)] }));
        this.runJob('site-audit', this.state.audSite); },
      audRows: audits.map(a => ({ ...a,
        stBg: stBg[a.status] || 'var(--panel-2)',
        done: a.status === 'Published' || a.status === 'Complete',
        pubLabel: a.pub ? 'Unpublish' : 'Publish',
        cancellable: a.status === 'Running' || a.status === 'Queued',
        togglePub: () => this.setState(st => ({ audits: (st.audits || this.AUDITS_INIT).map(x => x.id === a.id ? { ...x, pub: !x.pub, status: x.pub ? 'Complete' : 'Published' } : x) })),
        copyLink: () => { try { navigator.clipboard.writeText('https://anchor.host/site-audits/' + a.id + '?key=…'); } catch (e) {}
          this.setState({ copied: 'aud' + a.id }); clearTimeout(this._ct); this._ct = setTimeout(() => this.setState({ copied: '' }), 1400); },
        view: () => {},
        mark: s.copied === 'aud' + a.id ? 'Copied ✓' : 'Copy link',
        cancel: () => this.setState(st => ({ audits: (st.audits || this.AUDITS_INIT).filter(x => x.id !== a.id) })) })),
      audEmpty: false, audEmptyText: '',
      ...(this._hydrated ? this.realAuditsVals(s) : {})
    };
  }

  computeReports(s, isOp) {
    const targets = s.repMode === 'Site' ? this.FLEET.map(f => f.name) : this.ACCOUNTS.map(a => a.name);
    const target = targets.includes(s.repTarget) ? s.repTarget : '';
    const schedules = s.schedules || this.SCHED_INIT;
    return {
      repModeChips: ['Site', 'Account'].map(label => ({ label,
        bg: s.repMode === label ? 'var(--brand-soft)' : 'var(--paper)', fg: s.repMode === label ? 'var(--brand-ink)' : 'var(--ink-dim)', bd: s.repMode === label ? 'var(--brand)' : 'var(--rule)',
        go: () => this.setState(st => st.repMode === label ? {} : { repMode: label, repTarget: '' }) })),
      repTarget: target || (s.repMode === 'Site' ? 'Select a site…' : 'Select an account…'),
      ddRepTOpen: s.ddOpen === 'repT',
      ddToggleRepT: () => this.setState(st => ({ ddOpen: st.ddOpen === 'repT' ? '' : 'repT', ddQ: '' })),
      ddRepTOpts: this.ddOpts(targets, target, 'repTarget'),
      repRange: s.repRange,
      ddRepROpen: s.ddOpen === 'repR',
      ddToggleRepR: () => this.setState(st => ({ ddOpen: st.ddOpen === 'repR' ? '' : 'repR', ddQ: '' })),
      ddRepROpts: this.ddOpts(['Last month', 'Last quarter', 'This year'], s.repRange, 'repRange'),
      repInt: s.repInt,
      ddRepIOpen: s.ddOpen === 'repI',
      ddToggleRepI: () => this.setState(st => ({ ddOpen: st.ddOpen === 'repI' ? '' : 'repI', ddQ: '' })),
      ddRepIOpts: this.ddOpts(['Monthly', 'Quarterly', 'Yearly'], s.repInt, 'repInt'),
      repEmail: s.repEmail, onRepEmail: e => this.setState({ repEmail: e.target.value }),
      repPreview: () => this.runJob('report-preview', target + ' · ' + this.state.repRange),
      repSend: () => this.runJob('report-send', target + ' → ' + this.state.repEmail),
      addSchedule: () => this.setState(st => ({ schedules: [...(st.schedules || this.SCHED_INIT), { id: 's' + Date.now(), target, interval: st.repInt, next: 'Aug 1', recipients: '1' }] })),
      schedRows: schedules.map(sr => ({ ...sr, edit: () => {},
        del: () => this.setState(st => ({ schedules: (st.schedules || this.SCHED_INIT).filter(x => x.id !== sr.id) })) })),
      repSendMsg: '', repHasSendMsg: false, repPreviewOpen: false, repPreviewHtml: '', repPreviewLoading: false,
      closeRepPreview: () => {}, schedEmpty: false, repPreviewReady: false,
      schedEditOpen: false, schedIntChips: [], schedEditEmail: '', onSchedEmail: () => {}, closeSchedEdit: () => {}, saveSchedEdit: () => {},
      ...(this._hydrated ? this.realReportsVals(s) : {})
    };
  }

  computeArchives(s) {
    const list = s.archList || this.ARCH_INIT;
    return {
      archTotal: list.length + ' archives · 8.9 GB on Backblaze B2',
      archQ: s.archQ || '', onArchQ: e => this.setState({ archQ: e.target.value }),
      archUrl: s.archUrl, onArchUrl: e => this.setState({ archUrl: e.target.value, archErr: false }),
      archBd: s.archErr ? 'var(--bad)' : 'var(--rule)', archErr: s.archErr,
      storeArch: () => { const u = this.state.archUrl.trim();
        if (!u.toLowerCase().endsWith('.zip')) { this.setState({ archErr: true }); return; }
        const name = u.split('/').pop();
        this.setState(st => ({ archList: [{ id: 'ar' + Date.now(), name, size: '—', mod: 'storing', storing: true }, ...(st.archList || this.ARCH_INIT)], archUrl: '' }));
        this.runJob('archive-store', name); },
      archRows: list.map(ar => ({ ...ar,
        mark: s.copied === ar.id ? 'Copied ✓' : 'Share link (7d)',
        share: () => { try { navigator.clipboard.writeText('https://f002.backblazeb2.com/anchor-archives/' + ar.name + '?auth=…'); } catch (e) {}
          this.setState({ copied: ar.id }); clearTimeout(this._ct); this._ct = setTimeout(() => this.setState({ copied: '' }), 1400); },
        archCanDelete: true,
        del: () => this.setState(st => ({ archList: (st.archList || this.ARCH_INIT).filter(x => x.id !== ar.id) })) })),
      archEmpty: false, archEmptyText: '', archStoreMsg: '', archHasStoreMsg: false,
      ...(this._hydrated ? this.realArchivesVals(s) : {})
    };
  }

  computeSettings(s) {
    const isOp = ((window.CC_BOOT && window.CC_BOOT.dcRole) || this.props.role || 'operator') === 'operator';
    // Customers get Cookbook only. Branding, Providers, Site defaults,
    // SSH keys (the fleet management key) and Handbook are operator
    // surfaces — hidden here AND admin-gated server-side (GET /defaults/,
    // /keys/, /processes/ all 403 for non-admins). A customer landing on a
    // hidden tab id falls through to Cookbook.
    const tab = (!isOp && s.setTab !== 'cookbook') ? 'cookbook' : s.setTab;
    const tabs = [...(isOp
      ? [['branding', 'Branding'], ['providers', 'Providers'], ['defaults', 'Site defaults'], ['keys', 'SSH keys'], ['cookbook', 'Cookbook'], ['handbook', 'Handbook']]
      : [['cookbook', 'Cookbook']])].map(([id, label]) => ({ label,
      fg: tab === id ? 'var(--ink)' : 'var(--ink-dim)',
      bg: tab === id ? 'var(--panel-2)' : 'transparent',
      go: () => this.setState({ setTab: id }) }));
    // Real installs (CC_BOOT present) start every card EMPTY until
    // realSettingsVals hydrates — the design samples below are for the DC
    // editor preview only (the global mock-flash rule).
    const booted = !!window.CC_BOOT;
    const keys = s.sshKeys || (booted ? [] : this.KEYS_INIT);
    return {
      setTabs: tabs,
      setTabBrand: isOp && tab === 'branding', setTabProv: tab === 'providers', setTabDef: tab === 'defaults',
      setTabKeys: tab === 'keys', setTabCook: tab === 'cookbook', setTabHand: tab === 'handbook',
      brandName: s.brandName, onBrandName: e => this.setState({ brandName: e.target.value }),
      cliAddress: 'https://captaincore-api.example.com', onCliAddress: () => {},
      cliAddressHint: 'Set by captaincore connect --server-url on the CLI server, or type it here.',
      brandSwatches: (booted ? [] : [['primary', '#3b82c4'], ['success', '#22a06b'], ['warning', '#d9a406'], ['error', '#d94a3d'], ['accent', '#7c5cff']]).map(([k, c]) => ({ k, c, on: () => {} })),
      brandSaveLabel: s.copied === 'brand' ? 'Saved ✓' : 'Save branding',
      saveBrand: () => { this.setState({ copied: 'brand' }); clearTimeout(this._ct); this._ct = setTimeout(() => this.setState({ copied: '' }), 1400); },
      provRows: (booted ? [] : [
        { name: 'Kinsta', sub: 'Connected · 82 sites', dot: 'var(--ok)', action: 'Verify', canImport: true },
        { name: 'WP Engine', sub: 'Connected · 24 sites', dot: 'var(--ok)', action: 'Verify', canImport: true },
        { name: 'Rocket.net', sub: 'Connected · 12 sites', dot: 'var(--ok)', action: 'Verify', canImport: true },
        { name: 'GridPane', sub: 'Token expired — reconnect required', dot: 'var(--bad)', action: 'Reconnect', canImport: false },
        { name: 'Envato', sub: 'Connected · plugin & theme purchases', dot: 'var(--ok)', action: 'Verify', canImport: false }
      ]).map(p => ({ ...p,
        verify: () => this.runJob(p.action.toLowerCase() + '-provider', p.name),
        doImport: () => this.runJob('provider-import', p.name + ' — remote sites + billing preview') })),
      defRows: (booted ? [] : [['Default email', 'support@anchor.host'], ['Timezone', 'America/New_York'], ['Recipes on new site', 'security-baseline · smtp-setup'], ['Default users', 'anchor-admin (Administrator)']]).map(([k, v]) => ({ k, v })),
      keyRows: keys.map(k => ({ ...k, notPrimary: !k.primary, makePrimary: () => {},
        del: () => this.setState(st => ({ sshKeys: (st.sshKeys || this.KEYS_INIT).filter(x => x.id !== k.id) })) })),
      keysEmpty: false, newKey: () => {},
      keyDlgOpen: false, keyTitle: '', onKeyTitle: () => {}, keyBody: '', onKeyBody: () => {}, keyErr: '', keyHasErr: false,
      keyPrimaryBg: 'var(--rule)', keyPrimaryJust: 'flex-start', toggleKeyPrimary: () => {},
      keySaveLabel: 'Add key', keySaveOpacity: '1', closeKeyDlg: () => {}, saveKey: () => {},
      rotateKey: () => this.runJob('rotate-management-key', 'fleet-wide SSH key rotation'),
      // Management-key card is design-sample only (fake fingerprint, no rotate
      // route) — never render it on the real app.
      keysShowMgmt: !window.CC_BOOT,
      recipeRows: (booted ? [] : [
        { name: 'Install security baseline', vis: 'Public', runs: '142' },
        { name: 'Deploy SMTP via Mailgun', vis: 'Public', runs: '96' },
        { name: 'Clean transients + optimize DB', vis: 'Private', runs: '61' },
        { name: 'Set up Fathom analytics', vis: 'Public', runs: '38' }
      ]).map(r => ({ ...r, hasRuns: true, canEdit: true, visBg: r.vis === 'Public' ? 'var(--ok-soft)' : 'var(--panel-2)',
        run: () => { this.runJob('recipe', r.name); this.setState({ dockOpen: true }); } })),
      recipePubShow: true,
      cookScopeTabs: [['mine', 'Mine'], ['system', 'System']].map(([id, label], i) => ({ label,
        fg: i === 1 ? 'var(--ink)' : 'var(--ink-dim)', bg: i === 1 ? 'var(--panel-2)' : 'transparent',
        go: () => this.setState({ cookScope: id }) })),
      cookTabEmpty: false, cookTabEmptyText: '',
      handRows: (booted ? [] : [
        { name: 'New site onboarding', updated: 'Jun 12' },
        { name: 'Site migration checklist', updated: 'May 30' },
        { name: 'Incident response — malware', updated: 'Apr 22' },
        { name: 'Offboarding a customer', updated: 'Feb 14' }
      ]).map(h => ({ ...h })),
      recipeDlgOpen: false, recipeDlgEditing: false, recipeDlgTitle: 'New recipe', recipeTitle: '', recipeContent: '',
      onRecipeTitle: () => {}, onRecipeContent: () => {}, recipePublicBg: 'var(--rule)', recipePublicJust: 'flex-start',
      toggleRecipePublic: () => {}, newRecipe: () => {}, closeRecipeDlg: () => {}, saveRecipe: () => {}, deleteRecipe: () => {},
      procDlgOpen: false, procDlgName: '', procDlgBody: '', closeProcDlg: () => {},
      procEditOpen: false, procName: '', procTime: '', procQty: '', procRepeatLabel: 'As needed', procRepeatOpen: false,
      procRepeatToggle: () => {}, procRepeatOpts: [], procDescRef: () => {}, onProcDesc: () => {},
      onProcName: () => {}, onProcTime: () => {}, onProcQty: () => {}, closeProcEdit: () => {}, saveProcess: () => {},
      defDlgOpen: false, defEmail: '', defTimezone: '', onDefEmail: () => {}, onDefTimezone: () => {},
      openDefaults: () => {}, closeDefaults: () => {}, saveDefaults: () => {},
      defRecipeChips: [], defUserRows: [], addDefUser: () => {},
      provShowAdd: false, addProvider: () => {}, provDlgOpen: false, provDlgEditing: false, provDlgTitle: 'Add provider',
      provName: '', onProvName: () => {}, provTypeLabel: 'Select type…', provTypeOpen: false, toggleProvType: () => {},
      closeProvType: () => {}, provTypeOpts: [], provCredRows: [], addProvCred: () => {}, closeProvider: () => {},
      saveProvider: () => {}, deleteProvider: () => {},
      ...(this.kinstaLinksVals ? this.kinstaLinksVals(s) : {}),
      ...(this._hydrated ? this.realSettingsVals(s) : {})
    };
  }

  computeProfile(s) {
    const sessions = s.sessions || this.SESS_INIT;
    return {
      profName: s.profName, onProfName: e => this.setState({ profName: e.target.value }),
      profFirst: s.profFirst || '', onProfFirst: e => this.setState({ profFirst: e.target.value }),
      profLast: s.profLast || '', onProfLast: e => this.setState({ profLast: e.target.value }),
      profEmail: s.profEmail, onProfEmail: e => this.setState({ profEmail: e.target.value }),
      profSaveLabel: s.copied === 'prof' ? 'Saved ✓' : 'Save profile',
      saveProfile: () => { this.setState({ copied: 'prof' }); clearTimeout(this._ct); this._ct = setTimeout(() => this.setState({ copied: '' }), 1400); },
      tfaOff: s.tfa === 'off', tfaSetup: s.tfa === 'setup', tfaOn: s.tfa === 'on',
      tfaLabel: s.tfa === 'on' ? 'On' : 'Off',
      tfaBg: s.tfa === 'on' ? 'var(--ok-soft)' : 'var(--panel-2)',
      tfaStart: () => this.setState({ tfa: 'setup', tfaCode: '' }),
      tfaCode: s.tfaCode, onTfaCode: e => this.setState({ tfaCode: e.target.value }),
      tfaActivate: () => { if (this.state.tfaCode.trim().length === 6) this.setState({ tfa: 'on' }); },
      tfaDisable: () => this.setState({ tfa: 'off' }),
      appPwShown: !!s.appPw, appPw: s.appPw, appPwName: 'Sample password',
      apRows: [
        { name: 'CaptainCore CLI', meta: 'created Dec 16, 2025 · last used Feb 7', revoke: () => {} },
        { name: 'Coding agent', meta: 'created Feb 19 · never used', revoke: () => {} }
      ],
      apLoading: false, apEmpty: false, apName: s.apName || '', onApName: e => this.setState({ apName: e.target.value }),
      apNameRef: () => {},
      apCreate: () => this.setState({ appPw: 'ccpw_' + Math.random().toString(36).slice(2, 10) + Math.random().toString(36).slice(2, 6), appPwName: this.state.apName || 'New password' }),
      appPwMark: s.copied === 'apppw' ? 'Copied ✓' : 'Copy',
      copyAppPw: () => { try { navigator.clipboard.writeText(this.state.appPw); } catch (e) {}
        this.setState({ copied: 'apppw' }); clearTimeout(this._ct); this._ct = setTimeout(() => this.setState({ copied: '' }), 1400); },
      sessRows: sessions.map(se => ({ ...se, killable: !se.current,
        kill: () => this.setState(st => ({ sessions: (st.sessions || this.SESS_INIT).filter(x => x.id !== se.id) })) })),
      killOthers: () => this.setState(st => ({ sessions: (st.sessions || this.SESS_INIT).filter(x => x.current) })),
      profPw: '', onProfPw: () => {}, profMsg: '', profHasMsg: false, tfaSecret: '', tfaHasSecret: false,
      ...(this.mcpVals ? this.mcpVals(s) : {}),
      apiDocsView: () => {}, apiDocsDownload: () => {}, adOpen: false, adLoading: false, adReady: false,
      legacyUiBg: 'var(--rule)', legacyUiJust: 'flex-start', toggleLegacyUi: () => {},
      adClose: () => {}, adScrollRef: () => {}, adBodyRef: () => {}, adTocRows: [],
      ...(this._hydrated ? this.realProfileVals(s) : {})
    };
  }

  runJob(label, target) {
    this.setState(st => ({ jobs: [{ id: Date.now(), label, target, state: 'running', pct: 4 }, ...st.jobs] }));
  }
  openSite(id, env) {
    id = String(id);
    this.setState({ route: 'site', siteId: id, siteTab: 'overview', env: env || 'Production', qsOpen: '', bkOpen: '', paletteOpen: false, capSel: '', capLimit: 60 });
  }

  computeList(s, isOp) {
    if (this._hydrated && s.route === 'sites' && !this._siteFilters && !this._siteFiltersLoading) setTimeout(() => this.loadSiteFilters(), 0);
    const healthOf = x => this.siteHealthOf(x);
    const fleet = isOp ? this.FLEET : this.FLEET.filter(x => x.owned);
    const nq = s.q.trim().toLowerCase();
    const inactive = v => !v || v === 'Any' || v === 'All';
    const cntBy = fn => { const m = {}; fleet.forEach(x => { const k = fn(x); if (k) m[k] = (m[k] || 0) + 1; }); return m; };
    const plugCnt = {}; fleet.forEach(x => Object.keys(x.plugins || {}).forEach(sl => { plugCnt[sl] = (plugCnt[sl] || 0) + 1; }));
    const withPlug = inactive(s.fPlugin) ? [] : fleet.filter(x => (x.plugins || {})[s.fPlugin]);
    const verCnt = {}; const statCnt = {};
    withPlug.forEach(x => { const p = x.plugins[s.fPlugin]; verCnt[p.v] = (verCnt[p.v] || 0) + 1; statCnt[p.status] = (statCnt[p.status] || 0) + 1; });
    const conds = [];
    if (s.fUnassigned) conds.push(x => !!x.unassigned);
    if (s.fRemoved) conds.push(x => !!x.removed);
    if (!inactive(s.fProv)) conds.push(x => x.provider === s.fProv);
    if (!inactive(s.fServer)) conds.push(x => x.server === s.fServer);
    if (!inactive(s.fBackup)) conds.push(x => x.backup === s.fBackup);
    if (!inactive(s.fCore)) conds.push(x => x.core === s.fCore);
    // Network: multisite / Freighter host / tenant from /sites `network`;
    // 'Any network' matches all three.
    if (!inactive(s.fNet)) conds.push(x => s.fNet === 'Any network' ? x.netType !== 'Standalone' : x.netType === s.fNet);
    // Email (/sites `email`, see EmailRoute; customers see their own sites): one group per route,
    // plus 'Not Anchor Mailgun' and 'Needs attention' across groups.
    if (!inactive(s.fEmail)) conds.push(x => s.fEmail === 'Needs attention' ? x.emailIssues.length > 0
      : s.fEmail === 'Not Anchor Mailgun' ? x.emailStatus !== 'anchor' && x.emailStatus !== ''
      : x.emailGroup === s.fEmail);
    if (this._hydrated) {
      // Theme/plugin resolve server-side (see sites-filters.js). One combined
      // cond over the matched site-id set; while loading, don't hide anything.
      if (!inactive(s.fTheme) || !inactive(s.fPlugin)) {
        conds.push(x => this._filterMatch instanceof Set ? this._filterMatch.has(String(x.id)) : true);
      }
    } else {
      if (!inactive(s.fTheme)) conds.push(x => x.theme === s.fTheme);
      if (!inactive(s.fPlugin)) conds.push(x => { const p = (x.plugins || {})[s.fPlugin];
        if (!p) return false;
        if (!inactive(s.fPlugVer)) { const eq = p.v === s.fPlugVer; if (s.fPlugVerIs === 'IS' ? !eq : eq) return false; }
        if (!inactive(s.fPlugStatus)) { const eq = p.status === s.fPlugStatus; if (s.fPlugIs === 'IS' ? !eq : eq) return false; }
        return true; });
    }
    const selLabels = Object.keys(s.labelsSel).filter(k => s.labelsSel[k]);
    const passFacets = x => conds.length === 0 || (s.fOp === 'AND' ? conds.every(c => c(x)) : conds.some(c => c(x)));
    const filtered = fleet.filter(x => (!nq || x.name.includes(nq) || x.account.toLowerCase().includes(nq))
      && passFacets(x)
      && (!s.fStatus || ((x.health || {}).state || 'ok') === s.fStatus)
      && (selLabels.length === 0 || (x.labels || []).some(l => selLabels.includes(l))));
    const facetOpts = (cntMap, cur, key, extraReset) => {
      const items = ['Any', ...Object.keys(cntMap).sort()];
      const nq2 = s.ddQ.trim().toLowerCase();
      return (nq2 ? items.filter(i => i.toLowerCase().includes(nq2)) : items).map(label => ({ label,
        badge: label === 'Any' ? '' : (cntMap[label] || 0) + ' sites',
        mark: label === cur ? '✓' : '',
        bg: label === cur ? 'var(--brand-soft)' : 'transparent',
        pick: () => this.setState({ [key]: label, ddOpen: '', ddQ: '', sitesPage: 1, ...(extraReset || {}) }) }));
    };
    const mkFacet = (id, base, cur, opts) => ({ id,
      label: inactive(cur) ? base : base + ' · ' + cur,
      bg: inactive(cur) ? 'var(--paper)' : 'var(--brand-soft)',
      fg: inactive(cur) ? 'var(--ink-dim)' : 'var(--brand-ink)',
      bd: inactive(cur) ? 'var(--rule)' : 'var(--brand)',
      open: s.ddOpen === id,
      toggle: () => this.setState(st => ({ ddOpen: st.ddOpen === id ? '' : id, ddQ: '' })),
      opts });
    // Facet definitions for the "+ Filter" builder — only ACTIVE facets render
    // as chips; the plugin chip opens a Version/Status popover (see app.html).
    const facetDefs = [
      { id: 'fProv', base: 'Provider', cur: s.fProv, opts: () => facetOpts(cntBy(x => x.provider), s.fProv, 'fProv') },
      // Our own servers (operators; /sites `server`). Offered only when a site is on one.
      ...(fleet.some(x => x.server) || !inactive(s.fServer) ? [{ id: 'fServer', base: 'Server', cur: s.fServer, opts: () => facetOpts(cntBy(x => x.server), s.fServer, 'fServer') }] : []),
      { id: 'fBackup', base: 'Backup', cur: s.fBackup, opts: () => facetOpts(cntBy(x => x.backup), s.fBackup, 'fBackup') },
      { id: 'fCore', base: 'Core', cur: s.fCore, opts: () => facetOpts(cntBy(x => x.core), s.fCore, 'fCore') },
      { id: 'fNet', base: 'Network', cur: s.fNet, opts: () => { const m = cntBy(x => x.netType || 'Standalone');
          m['Any network'] = fleet.filter(x => x.netType && x.netType !== 'Standalone').length;
          return facetOpts(m, s.fNet, 'fNet'); } },
      ...(fleet.some(x => x.emailStatus) || !inactive(s.fEmail) ? [{ id: 'fEmail', base: 'Email', cur: s.fEmail, opts: () => { const m = cntBy(x => x.emailGroup);
          m['Not Anchor Mailgun'] = fleet.filter(x => x.emailStatus && x.emailStatus !== 'anchor').length;
          m['Needs attention'] = fleet.filter(x => x.emailIssues.length > 0).length;
          return facetOpts(m, s.fEmail, 'fEmail'); } }] : []),
      // Theme and Plugin chips open a Version/Status popover (sub: 'theme' |
      // 'plugin'); the sub-facet state keys live on SUB_KEYS in sites-filters.js.
      { id: 'fTheme', base: 'Theme', cur: s.fTheme, sub: 'theme', opts: () => this._hydrated
          ? this.filterFacetOpts(this.THEME_OPTIONS, s.fTheme, 'fTheme', { fThemeVer: 'Any', fThemeStatus: 'Any' })
          : facetOpts(cntBy(x => x.theme), s.fTheme, 'fTheme', { fThemeVer: 'Any', fThemeStatus: 'Any' }) },
      { id: 'fPlugin', base: 'Plugin', cur: s.fPlugin, sub: 'plugin', opts: () => this._hydrated
          ? this.filterFacetOpts(this.PLUGIN_OPTIONS, s.fPlugin, 'fPlugin', { fPlugVer: 'Any', fPlugStatus: 'Any' })
          : facetOpts(plugCnt, s.fPlugin, 'fPlugin', { fPlugVer: 'Any', fPlugStatus: 'Any' }) }
    ];
    const activeFacets = facetDefs.filter(d => !inactive(d.cur));
    const unassignedCnt = fleet.filter(x => x.unassigned).length;
    const removedCnt = fleet.filter(x => x.removed).length;
    const labelCnt = {};
    fleet.forEach(x => { [...new Set(x.labels || [])].forEach(l => { if (l) labelCnt[l] = (labelCnt[l] || 0) + 1; }); });
    const chip = (label, cur, key) => ({ label,
      bg: cur === label ? 'var(--brand-soft)' : 'var(--paper)',
      fg: cur === label ? 'var(--brand-ink)' : 'var(--ink-dim)',
      bd: cur === label ? 'var(--brand)' : 'var(--rule)',
      go: () => this.setState({ [key]: label }) });
    const selIds = filtered.filter(x => s.sel[x.id]).map(x => x.id);
    // Pagination — rendering thousands of rows makes every re-render (⌘K,
    // theme toggle) janky. Slice to a page; clamp when filters shrink results.
    const PAGE = this.pageSize();
    const totalPages = Math.max(1, Math.ceil(filtered.length / PAGE));
    const pageNum = Math.min(Math.max(1, s.sitesPage || 1), totalPages);
    const pageStart = (pageNum - 1) * PAGE;
    const SITE_COLS = [
      { label: 'Site', k: 'name', val: x => (x.name || '').toLowerCase() },
      { label: 'Status', k: 'status', val: x => ({ down: 0, attention: 1, removed: 2 })[(x.health || {}).state] ?? 3 },
      { label: 'Environments', k: 'envs', val: x => (x.environmentsRaw && x.environmentsRaw.length) || String(x.envs || '').split('\u00b7').length },
      // Customers' sites are all at one host, so the column is operators' only.
      ...(isOp ? [{ label: 'Provider', k: 'provider', val: x => x.provider || '' }] : []),
      { label: 'Core', k: 'core', val: x => x.core || '' },
      // Visits / yr or Size, picked from the column's header menu (sites-status.js).
      this.siteMetricCol ? this.siteMetricCol(s) : { label: 'Visits / yr', k: 'visits', val: x => parseInt(String(x.visits).replace(/\D/g, ''), 10) || 0 }
    ];
    const sorted = this.sortRows('sitesSort', SITE_COLS, filtered).slice(pageStart, pageStart + PAGE);
    const thumbOf = (x, size) => {
      const ru = (window.CC_BOOT && window.CC_BOOT.remoteUploadUri) || '';
      if (!ru || !x.site) return '';
      const envsRaw = x.environmentsRaw || [];
      const er = envsRaw.find(e => e.environment === 'Production' && e.screenshot_base) || envsRaw.find(e => e.screenshot_base);
      if (!er) return '';
      return ru + x.site + '_' + x.id + '/' + (er.environment || 'Production').toLowerCase() + '/screenshots/' + er.screenshot_base + '_thumb-' + size + '.jpg';
    };
    const showAcct = isOp || (this.ACCOUNTS || []).length > 1;
    const rows = sorted.map(x => { const [health, dot] = healthOf(x); return { ...x, health, dot, ...this.siteStatusCell(x),
      acctLine: showAcct ? x.account : '',
      metricVal: this.siteMetricCell ? this.siteMetricCell(s, x) : x.visits,
      mono: (x.name || '?').slice(0, 2).toUpperCase(),
      removedChip: !!x.removed,
      thumb: thumbOf(x, 100), hasThumb: !!thumbOf(x, 100),
      thumbLarge: thumbOf(x, 800), hasThumbLarge: !!thumbOf(x, 800),
      ...this.siteEnvChips(x),
      envCards: ((x.environmentsRaw && x.environmentsRaw.length) ? x.environmentsRaw : [{ environment: 'Production', core: x.core, home_url: x.home_url, visits: x.visits, storage: '', screenshot_base: '' }]).map(e => {
        const en = e.environment || 'Production';
        const ru = (window.CC_BOOT && window.CC_BOOT.remoteUploadUri) || '';
        const shot = (ru && x.site && e.screenshot_base) ? ru + x.site + '_' + x.id + '/' + en.toLowerCase() + '/screenshots/' + e.screenshot_base + '_thumb-800.jpg' : '';
        return {
          env: en.toUpperCase(),
          envBg: en === 'Production' ? 'var(--ok-soft)' : 'var(--panel-2)',
          envFg: en === 'Production' ? 'var(--ok)' : 'var(--ink-dim)',
          core: e.core || x.core || '', url: e.home_url || '',
          visits: e.visits ? Number(e.visits).toLocaleString() : '\u2014',
          storage: e.storage ? this.fmtStorage(e.storage) : '\u2014',
          shot, hasShot: !!shot,
          shotRef: el => this.thumbFallbackRef(el),
          visit: (ev) => { ev.stopPropagation(); if (e.home_url) this.safeOpen(e.home_url); },
          manage: (ev) => { ev.stopPropagation(); this.openSite(x.id, en); },
          login: (ev) => { ev.stopPropagation(); if (this._hydrated) this.magicLogin(x.id, en.toLowerCase()); else this.runJob('magiclogin', x.name); } };
      }),
      wpLogin: (e) => { e.stopPropagation(); if (this._hydrated) this.magicLogin(x.id, 'production'); else this.runJob('magiclogin', x.name); },
      updLabel: x.updates ? x.updates + ' pending' : '—',
      updBg: x.updates ? 'var(--warn-soft)' : 'transparent',
      updFg: x.updates ? 'var(--ink)' : 'var(--ink-dim)',
      check: s.sel[x.id] ? '✓' : '', checkBg: s.sel[x.id] ? 'var(--brand)' : 'var(--paper)',
      toggle: (e) => { e.stopPropagation(); this.setState(st => ({ sel: { ...st.sel, [x.id]: !st.sel[x.id] } })); },
      open: () => this.openSite(x.id),
      ctx: (e) => this.openCtxMenu(e, this.siteCtxEntries(x)),
      thumbRef: el => this.thumbFallbackRef(el),
      openTerm: (e) => { e.stopPropagation(); this.setState({ dockOpen: true }); } }; });
    const envCount = filtered.reduce((n, x) => n + (x.envs.includes('Staging') ? 2 : 1), 0);
    const allSel = filtered.length > 0 && selIds.length === filtered.length;
    // Pinned strip — client-side (localStorage) quick access above the list.
    const pinIds = this.pinnedIds();
    const byId = {}; fleet.forEach(x => { byId[String(x.id)] = x; });
    const pinnedStrip = pinIds.map(id => byId[id]).filter(Boolean).map(x => { const [health, dot] = healthOf(x);
      return { id: x.id, name: x.name, dot,
        open: () => this.openSite(x.id),
        ctx: (e) => this.openCtxMenu(e, this.siteCtxEntries(x)),
        unpin: (e) => { e.stopPropagation(); this.togglePin(x.id); } }; });
    // Shimmer rows while the real fleet hydrates (same booted/_hydrated gate as
    // homeSkel). Empty once hydrated, so the skeleton markup renders nothing.
    const sitesSkel = !!window.CC_BOOT && !this._hydrated;
    const countLabel = sitesSkel ? 'Loading fleet…' : filtered.length + ' site' + (filtered.length === 1 ? '' : 's') + ' · ' + envCount + ' environment' + (envCount === 1 ? '' : 's');
    return {
      pinnedShow: pinnedStrip.length > 0,
      pinnedStrip,
      sitesSkelRows: sitesSkel ? Array.from({ length: 6 }, () => ({})) : [],
      sitesCount: countLabel,
      screenSub: s.route === 'sites' ? countLabel : '',
      screenSubDisplay: s.route === 'sites' ? 'inline-block' : 'none',
      q: s.q, onQ: (e) => this.setState({ q: e.target.value, sitesPage: 1 }),
      ...this.pagerVals('sites', 'sitesPage', filtered.length, pageNum, totalPages, 'sites'),
      facets: activeFacets.map(d => ({
        ...mkFacet(d.id, d.base, d.cur, d.sub ? [] : d.opts()),
        ...(d.sub && this.subFacetVals ? { label: mkFacet(d.id, d.base, d.cur, []).label + this.subFacetSuffix(s, d.sub) } : {}),
        isPlugin: !!d.sub, notPlugin: !d.sub,
        ...(d.sub && this.subFacetVals ? this.subFacetVals(s, d.sub, verCnt, statCnt) : {}),
        clear: (e) => { e.stopPropagation();
          this.setState({ [d.id]: 'Any', ddOpen: '', ddQ: '', sitesPage: 1, ...(d.sub && this.subFacetReset ? this.subFacetReset(d.sub) : {}) });
          if (this._hydrated) this.applyServerFilter(); }
      })),
      addFilterOpen: s.ddOpen === 'addFilter',
      addFilterToggle: () => this.setState(st => ({ ddOpen: st.ddOpen === 'addFilter' ? '' : 'addFilter', ddQ: '', ddCat: '' })),
      addFilterShowCats: !s.ddCat,
      addFilterShowOpts: !!s.ddCat,
      addFilterCats: facetDefs.map(d => ({ label: d.base, cur: inactive(d.cur) ? '' : d.cur,
        pick: () => this.setState({ ddCat: d.id, ddQ: '' }) })),
      addFilterCatLabel: (facetDefs.find(d => d.id === s.ddCat) || {}).base || '',
      addFilterBack: () => this.setState({ ddCat: '', ddQ: '' }),
      addFilterOpts: s.ddCat ? (facetDefs.find(d => d.id === s.ddCat) || { opts: () => [] }).opts() : [],
      opShow: activeFacets.length + (s.fUnassigned ? 1 : 0) + (s.fRemoved ? 1 : 0) >= 2,
      opChips: ['AND', 'OR'].map(label => ({ label,
        bg: s.fOp === label ? 'var(--panel-2)' : 'transparent',
        fg: s.fOp === label ? 'var(--ink)' : 'var(--ink-dim)',
        go: () => { this.setState({ fOp: label }); if (this._hydrated) this.applyServerFilter(); } })),
      hasLabels: Object.keys(labelCnt).length > 0 || (isOp && (unassignedCnt > 0 || removedCnt > 0)),
      labelChips: [
        // Pending-removal queue: operator-only pseudo-label, same shape as
        // unassigned. This is how an operator finds sites awaiting deletion.
        ...(isOp && removedCnt > 0 ? [{ label: 'removal requested', n: removedCnt,
          bg: 'var(--bad-soft)', fg: 'var(--bad)',
          icon: this.LABEL_ICONS['mdi-alert'] || this.LABEL_ICONS['mdi-tag'],
          bd: s.fRemoved ? 'var(--bad)' : 'transparent',
          go: () => this.setState(st => ({ fRemoved: !st.fRemoved, sitesPage: 1 })) }] : []),
        // Unassigned rides with the labels as an operator-only pseudo-label.
        ...(isOp && unassignedCnt > 0 ? [{ label: 'unassigned', n: unassignedCnt,
          bg: 'var(--warn-soft)', fg: 'var(--ink)',
          icon: this.LABEL_ICONS['mdi-alert'] || this.LABEL_ICONS['mdi-tag'],
          bd: s.fUnassigned ? 'var(--warn)' : 'transparent',
          go: () => this.setState(st => ({ fUnassigned: !st.fUnassigned, sitesPage: 1 })) }] : []),
        ...Object.keys(labelCnt)
        .sort((a, b) => labelCnt[b] - labelCnt[a] || a.localeCompare(b))
        .map(label => {
          const fallbackColor = { down: 'red', 'domain-expired': 'red', 'dns-elsewhere': 'blue', moved: 'orange' };
          const fallbackIcon = { down: 'mdi-alert', 'domain-expired': 'mdi-calendar-remove', 'dns-elsewhere': 'mdi-dns', moved: 'mdi-swap-horizontal', note: 'mdi-tag', 'not-wordpress': 'mdi-cancel' };
          const meta = (this.LABEL_META && this.LABEL_META[label]) || {};
          const color = meta.color || fallbackColor[label] || 'grey';
          const icon = this.LABEL_ICONS[meta.icon || fallbackIcon[label]] || this.LABEL_ICONS['mdi-tag'];
          const [bg, fg, bd] = {
            red: ['var(--bad-soft)', 'var(--bad)', 'var(--bad)'],
            orange: ['var(--warn-soft)', 'var(--ink)', 'var(--warn)'],
            amber: ['var(--warn-soft)', 'var(--ink)', 'var(--warn)'],
            blue: ['var(--brand-soft)', 'var(--brand-ink)', 'var(--brand)'],
            green: ['var(--ok-soft)', 'var(--ok)', 'var(--ok)']
          }[color] || ['var(--panel-2)', 'var(--ink-dim)', 'var(--ink-dim)'];
          const on = !!s.labelsSel[label];
          return { label, n: labelCnt[label], bg, fg, icon, bd: on ? bd : 'transparent',
            go: () => this.setState(st => ({ labelsSel: { ...st.labelsSel, [label]: !st.labelsSel[label] } })) };
        })
      ],
      hasFilters: !!nq || conds.length > 0 || selLabels.length > 0,
      clearFilters: () => { this.setState({ q: '', fProv: 'Any', fServer: 'Any', fUnassigned: false, fRemoved: false, fBackup: 'Any', fCore: 'Any', fNet: 'Any', fEmail: 'Any', fTheme: 'Any', fPlugin: 'Any', fPlugVer: 'Any', fPlugStatus: 'Any', fPlugIs: 'IS', fPlugVerIs: 'IS', fThemeVer: 'Any', fThemeStatus: 'Any', fThemeIs: 'IS', fThemeVerIs: 'IS', fPlugHash: '', fThemeHash: '', ddCat: '', labelsSel: {} }); this._filterMatch = null; if (this.applyServerFilter) this.applyServerFilter(); },
      // Filter-to-console (legacy parity): hand the whole filtered set — every
      // page, not just the visible one — to the dock terminal as its target
      // list. Only offered while a filter narrows the fleet, so a stray click
      // can't target thousands of sites.
      termFilterShow: (!!nq || conds.length > 0 || selLabels.length > 0) && filtered.length > 0,
      termFilterLabel: 'Console · ' + filtered.length,
      termFilterGo: () => this.openSitesTerminal(filtered, 'filtered sites'),
      hasSel: selIds.length > 0, selCount: selIds.length,
      clearSel: () => this.setState({ sel: {} }),
      selAllMark: allSel ? '✓' : '', selAllBg: allSel ? 'var(--brand)' : 'var(--paper)',
      toggleAll: () => this.setState({ sel: allSel ? {} : Object.fromEntries(filtered.map(x => [x.id, true])) }),
      bulkActions: [['Sync data', 'sync-data'], ['Update WP', 'update'], ['Back up', 'backup'], ['Apply HTTPS', 'apply-https'], ['Scan errors', 'scan-errors']].map(([label, tool]) => ({ label,
        go: async () => {
          if (!this._hydrated) { this.runJob(label.toLowerCase().replace(/ /g, '-'), selIds.length + ' sites'); this.setState({ sel: {}, dockOpen: true }); return; }
          // Selection is site-level; bulk-tools wants environment ids — use
          // each selected site's Production environment.
          const envIds = [];
          selIds.forEach(id => {
            const f = this.FLEET.find(x => String(x.id) === String(id));
            const envs = (f && f.environmentsRaw) || [];
            const prod = envs.find(e => e && (e.environment || 'Production') === 'Production') || envs[0];
            if (prod && prod.environment_id) envIds.push(prod.environment_id);
          });
          if (!envIds.length) { this.toast('No environments resolved for the selection', { kind: 'error' }); return; }
          if (!(await this.uiConfirm(label + ' on ' + envIds.length + ' site' + (envIds.length === 1 ? '' : 's') + ' (production)?', { label }))) return;
          const tid = this.toast(label + ' · dispatching to ' + envIds.length + ' sites…', { kind: 'loading' });
          this.api('/sites/bulk-tools', { method: 'POST', body: { tool, environments: envIds, params: {} } })
            .then(res => {
              if (res && res.code) { this.updateToast(tid, res.message || label + ' failed', { kind: 'error' }); return; }
              this.updateToast(tid, label + ' started on ' + envIds.length + ' site' + (envIds.length === 1 ? '' : 's'), { kind: 'success' });
              this.setState({ sel: {} });
            })
            .catch(() => this.updateToast(tid, label + ' failed to dispatch', { kind: 'error' }));
        } })).concat([{ label: 'Open in console',
        // Checked-subset variant of filter-to-console: preselect the checked
        // sites as the terminal target set. Selection is kept so the set can
        // be adjusted and re-sent.
        go: () => this.openSitesTerminal(filtered.filter(x => s.sel[x.id]), 'selected sites') }]),
      openNewSite: () => { const patch = { nsOpen: true, nsErrors: [] };
        // v1 parity (showNewSiteKinsta): customers default their first account as billing.
        if (!isOp && this.ACCOUNTS.length && !this.ACCOUNTS.find(a => a.id === String(this.state.nsBillingId))) patch.nsBillingId = this.ACCOUNTS[0].id;
        this.setState(patch); this.loadNsProviders(); this.verifyNsProvider(isOp); },
      closeNs: () => this.setState({ nsOpen: false }),
      nsOpen: s.nsOpen,
      // Import and Connect manually are operator-only — they assign sites to
      // accounts and bill them (POST /sites is also admin-gated server-side).
      // Customers only have New, so the tab row hides for them (nsShowTabs).
      // The old Request path (POST /site-requests) is gone from the dialog;
      // requests already on file still show in the queue (site-requests.js).
      nsPaths: [['kinsta', 'New site'], ['import', 'Import from provider'], ['manual', 'Connect manually']]
        .filter(([id]) => isOp || (id !== 'import' && id !== 'manual'))
        .map(([id, label]) => ({ label,
          bg: s.nsPath === id ? 'var(--brand-soft)' : 'var(--paper)', fg: s.nsPath === id ? 'var(--brand-ink)' : 'var(--ink-dim)', bd: s.nsPath === id ? 'var(--brand)' : 'var(--rule)',
          go: () => { this.setState({ nsPath: id }); if (id === 'import') setTimeout(() => this.primeImport(), 0); } })),
      nsIsKinsta: s.nsPath === 'kinsta',
      nsIsImport: s.nsPath === 'import' && isOp, nsIsManual: s.nsPath === 'manual' && isOp,
      nsName: s.nsName, onNsName: e => this.setState({ nsName: e.target.value }),
      // Kinsta caps site names at 5–32 chars (MyKinsta enforces the same range).
      nsNameCount: s.nsName.length + '/32',
      nsNameCountColor: s.nsName.length > 32 || (s.nsName.length > 0 && s.nsName.trim().length < 5) ? 'var(--bad)' : 'var(--ink-dim)',
      nsDomain: s.nsDomain, onNsDomain: e => this.setState({ nsDomain: e.target.value }),
      nsErrors: s.nsErrors.map(text => ({ text })),
      nsNotes: s.nsNotes, onNsNotes: e => this.setState({ nsNotes: e.target.value }),
      nsAddr: s.nsAddr, onNsAddr: e => this.setState({ nsAddr: e.target.value }),
      nsUser: s.nsUser, onNsUser: e => this.setState({ nsUser: e.target.value }),
      nsPass: s.nsPass, onNsPass: e => this.setState({ nsPass: e.target.value }),
      nsPort: s.nsPort, onNsPort: e => this.setState({ nsPort: e.target.value }),
      nsHome: s.nsHome, onNsHome: e => this.setState({ nsHome: e.target.value }),
      nsProtoChips: ['sftp', 'ssh'].map(l => chip(l, s.nsProto, 'nsProto')),
      // Provider connection picker (v1's Hosting Provider select). Shown only
      // when the caller can use more than one Kinsta connection; changing it
      // resets the clone source (cloning only works within one connection)
      // and re-verifies that connection's token.
      ...(() => {
        const provOpts = this._nsProvList || [{ id: String(NS_KINSTA_PROVIDER), label: (window.CC_BOOT && window.CC_BOOT.name) || 'Anchor Hosting' }];
        const provSel = String(s.nsProviderId || NS_KINSTA_PROVIDER);
        const provCur = provOpts.find(o => o.id === provSel) || provOpts[0];
        return {
          nsProvShow: provOpts.length > 1,
          nsProviderLabel: provCur.label,
          ddNsProvOpen: s.ddOpen === 'nsProv',
          ddToggleNsProv: e => this.ddToggleAt('nsProv', e),
          ddNsProvOpts: provOpts.map(o => ({ label: o.label, mark: o.id === provSel ? '✓' : '',
            bg: o.id === provSel ? 'var(--brand-soft)' : 'transparent',
            pick: () => { this.setState({ nsProviderId: o.id, nsClone: 'None (fresh install)', ddOpen: '', ddQ: '' });
              this.verifyNsProvider(isOp, o.id); } })),
          nsProvSel: provSel
        };
      })(),
      nsClone: s.nsClone,
      ddNsCloneOpen: s.ddOpen === 'nsClone',
      ddToggleNsClone: e => this.ddToggleAt('nsClone', e),
      // Clone sources must be Kinsta sites with a known provider_site_id on
      // the SELECTED provider connection — the clone API resolves
      // source_env_id from sites/{clone_site_id}/environments, and Kinsta
      // cannot clone across companies.
      // On our servers any site can be copied (from its latest backup), so
      // the list is built only while open and shows the first 50 matches.
      ddNsCloneOpts: s.ddOpen === 'nsClone' ? this.ddOpts(this.nsCloneSources(s).map(f => f.name), s.nsClone, 'nsClone').slice(0, 50) : [],
      nsDc: s.nsDc,
      // v1 parity: the clone API ignores region, so Datacenter hides while cloning.
      nsShowDc: s.nsClone.startsWith('None'),
      ddNsDcOpen: s.ddOpen === 'nsDc',
      ddToggleNsDc: e => this.ddToggleAt('nsDc', e),
      ddNsDcOpts: this.ddOpts(NS_DATACENTERS.map(d => d.title), s.nsDc, 'nsDc'),
      // Nearest-datacenter picker panel (dcpGeocode/dcpPick above).
      dcpOpen: !!s.dcpOpen,
      dcpToggle: () => this.setState(st => ({ dcpOpen: !st.dcpOpen, dcpErr: '', ddOpen: '' })),
      dcpQ: s.dcpQ || '', onDcpQ: e => this.setState({ dcpQ: e.target.value }),
      dcpKey: e => { if (e.key === 'Enter') this.dcpGeocode(); },
      dcpSearch: () => this.dcpGeocode(),
      dcpSearchLabel: s.dcpBusy ? 'Searching…' : 'Search',
      dcpErr: s.dcpErr || '', dcpErrShow: !!s.dcpErr,
      dcpResults: (this._dcpResults || []).map(p => ({ label: p.label, pick: () => this.dcpPick(p) })),
      dcpResultsShow: !!(this._dcpResults && this._dcpResults.length),
      dcpPlace: s.dcpPlace || '',
      dcpPlaceShow: !!s.dcpPlace && (this._dcpRanked || []).length > 0,
      dcpRanked: (s.dcpPlace ? (this._dcpRanked || []) : []).map(d => ({
        title: d.title, miles: d.miles.toLocaleString() + ' mi',
        mark: s.nsDc === d.title ? '✓' : '',
        bg: s.nsDc === d.title ? 'var(--brand-soft)' : 'transparent',
        pick: () => { this.nsPickDc(d); this.setState({ dcpOpen: false }); } })),
      ddRectTop: (s.ddRect || {}).top || 0, ddRectLeft: (s.ddRect || {}).left || 0, ddRectWidth: (s.ddRect || {}).width || 0,
      // v1 parity (new-site dialog admin section): assign shared-access accounts,
      // optionally marking ONE as customer contact and ONE as billing contact.
      nsShowAccounts: isOp,
      ddNsAcctsOpen: s.ddOpen === 'nsAccts',
      ddToggleNsAccts: e => this.ddToggleAt('nsAccts', e),
      ddNsAcctsOpts: (() => { const aq = s.ddQ.trim().toLowerCase();
        return this.ACCOUNTS.filter(a => !s.nsShared.includes(a.id) && (!aq || a.name.toLowerCase().includes(aq))).slice(0, 50)
          .map(a => ({ label: a.name, pick: () => this.setState(st => ({ nsShared: [...st.nsShared, a.id], ddOpen: '', ddQ: '' })) })); })(),
      nsAcctRows: s.nsShared.map(id => { const a = this.ACCOUNTS.find(x => x.id === id) || { name: id };
        const cust = s.nsCustomerId === id, bill = s.nsBillingId === id;
        return { name: a.name,
          custBg: cust ? 'var(--brand-soft)' : 'var(--panel-2)', custFg: cust ? 'var(--brand-ink)' : 'var(--ink-dim)',
          billBg: bill ? 'var(--ok-soft)' : 'var(--panel-2)', billFg: bill ? 'var(--ok)' : 'var(--ink-dim)',
          toggleCust: () => this.setState(st => ({ nsCustomerId: st.nsCustomerId === id ? '' : id })),
          toggleBill: () => this.setState(st => ({ nsBillingId: st.nsBillingId === id ? '' : id })),
          remove: () => this.setState(st => ({ nsShared: st.nsShared.filter(x => x !== id),
            nsCustomerId: st.nsCustomerId === id ? '' : st.nsCustomerId,
            nsBillingId: st.nsBillingId === id ? '' : st.nsBillingId })) }; }),
      nsVerifyChecking: s.nsVerify === 'checking',
      nsVerifyOutdated: s.nsVerify === 'outdated',
      nsCtaDim: s.nsPath === 'kinsta' && (s.nsVerify !== 'ok' || s.nsBusy) ? '.5' : '1',
      nsEnvChips: ['Production only', 'Production + Staging'].map(l => chip(l, s.nsEnvs, 'nsEnvs')),
      nsCta: { kinsta: s.nsBusy ? 'Creating…' : 'Create site',
        import: this.nsImportCta(s), manual: 'Connect site' }[s.nsPath],
      ...this.computeNsImport(s, isOp),
      ...this.nsVals(s, isOp),
      nsCreate: () => { const st = this.state;
        if (st.nsPath === 'kinsta' && this._nsSpots) { if (!st.nsBusy) this.createServerSite(); return; }
        if (st.nsPath === 'kinsta') { if (st.nsVerify !== 'ok' || st.nsBusy) return; this.createKinstaSite(); return; }
        else if (st.nsPath === 'import') { this.importProviderSites(); return; }
        else { if (this._hydrated) { this.submitManualSite(); return; }
          this.runJob('connect-site', (st.nsName || st.nsAddr || 'new site') + ' · ' + st.nsEnvs); }
        this.setState({ nsOpen: false, nsName: '', nsNotes: '', nsImportSel: {}, nsShared: [], nsCustomerId: '', nsBillingId: '', dockOpen: true }); },
      ...this.sitesViewVals(s),
      ...this.statusChipVals(s, fleet),
      siteGrid: isOp ? '36px 48px minmax(0,2fr) minmax(0,1.25fr) minmax(0,1fr) minmax(0,0.8fr) minmax(0,0.7fr) minmax(0,0.7fr)' : '36px 48px minmax(0,2fr) minmax(0,1.3fr) minmax(0,1fr) minmax(0,0.7fr) minmax(0,0.7fr)',
      siteProvCol: !!isOp,
      setViewTable: () => this.setState({ view: 'table', viewForced: true }), setViewCards: () => this.setState({ view: 'cards' }),
      setViewList: () => this.setState({ view: 'list' }),
      viewCtx: (e) => this.openSitesViewMenu(e),
      ...this.siteRequestsVals(s),
      listRows: rows,
      siteCols: this.siteMetricCols ? this.siteMetricCols(this.mkSortCols('sitesSort', SITE_COLS), s) : this.mkSortCols('sitesSort', SITE_COLS)
    };
  }

  // BIND zone text → staged editor rows, built for real provider exports
  // (Cloudflare's included). Owners become names relative to `zone`, a blank
  // owner repeats the previous line's, $ORIGIN/$TTL apply, ";" comments
  // outside quotes and ( … ) continuations fold away. TXT keeps its quoted
  // strings verbatim so a multi-string DKIM survives (dnsNormalizeValue leaves
  // quoted values alone), and rows carry `subs` so the save path never
  // re-splits a value on commas. Types the editor can't manage (SOA, NS, CAA…)
  // and owners outside the zone are skipped and tallied on `recs.skipped`.
  parseZone(text, zone) {
    const types = ['A', 'AAAA', 'ANAME', 'CNAME', 'MX', 'TXT', 'SPF', 'SRV', 'HTTP'];
    const apex = String(zone || '').trim().toLowerCase().replace(/\.$/, '');
    let origin = apex, defTtl = '3600', owner = '@';
    const recs = [], skipped = [], lines = [];
    let buf = null, depth = 0;
    (text || '').split('\n').forEach(raw => {
      let out = '', q = false;
      for (let i = 0; i < raw.length; i++) {
        const c = raw[i];
        if (q && c === '\\') { out += c + (raw[i + 1] || ''); i++; continue; }
        if (c === '"') q = !q;
        else if (!q && c === ';') break;
        else if (!q && (c === '(' || c === ')')) { depth = Math.max(0, depth + (c === '(' ? 1 : -1)); out += ' '; continue; }
        out += c;
      }
      if (buf) buf.text += ' ' + out; else buf = { text: out, inherit: /^[ \t]/.test(raw) };
      if (!depth) { lines.push(buf); buf = null; }
    });
    if (buf) lines.push(buf);
    // Owner → fully qualified, no final dot. A bare name already ending in the
    // zone counts as absolute: exports often drop that dot (Cloudflare's SOA).
    const abs = n => { n = n.toLowerCase();
      if (n === '@') return origin;
      if (n.endsWith('.')) return n.slice(0, -1);
      if (apex && (n === apex || n.endsWith('.' + apex))) return n;
      return origin ? n + '.' + origin : n; };
    const rel = n => { const f = abs(n);
      if (!apex) return f || '@';
      return f === apex ? '@' : f.endsWith('.' + apex) ? f.slice(0, -apex.length - 1) : null; };
    // Hostname targets: @ and single labels resolve against $ORIGIN; a dotted
    // bare name is already a hostname (the editor's convention, see
    // dnsNormalizeValue) and only gains the final dot.
    const host = n => n === '@' ? origin + '.' : n.includes('.') ? n.replace(/\.?$/, '.') : n + '.' + origin + '.';
    lines.forEach(({ text: l, inherit }) => {
      const toks = [...l.matchAll(/\S+/g)];
      if (!toks.length) return;
      const first = toks[0][0], arg = toks[1] ? toks[1][0] : '';
      if (first.startsWith('$')) {
        if (/^\$ORIGIN$/i.test(first) && arg) origin = abs(arg);
        if (/^\$TTL$/i.test(first) && /^\d+$/.test(arg)) defTtl = arg;
        return;
      }
      let i = 0, ttl = '';
      if (!inherit) { owner = first; i = 1; }
      for (; i < toks.length; i++) {
        const t = toks[i][0];
        if (/^\d+$/.test(t)) ttl = t;
        else if (!/^(IN|CH|HS|CS)$/i.test(t)) break;
      }
      if (i >= toks.length) return;
      const type = toks[i][0].toUpperCase();
      const raw = l.slice(toks[i].index + toks[i][0].length).trim();
      const name = rel(owner);
      if (!types.includes(type)) { skipped.push(type); return; }
      if (name === null) { skipped.push('outside ' + apex); return; }
      if (!raw) return;
      const parts = raw.split(/\s+/);
      let subs = null, value = raw;
      if (type === 'MX') {
        const [p, h] = parts.length > 1 ? parts : ['10', parts[0]];
        subs = [{ priority: p, server: host(h) }];
        value = p + ' ' + subs[0].server;
      } else if (type === 'SRV') {
        subs = [{ priority: parts[0] || '0', weight: parts[1] || '0', port: parts[2] || '0', host: parts[3] ? host(parts[3]) : '' }];
        value = [subs[0].priority, subs[0].weight, subs[0].port, subs[0].host].join(' ');
      } else if (type === 'CNAME') {
        value = host(parts[0]);
      } else if (type === 'ANAME') {
        value = host(parts[0]); subs = [{ value }];
      } else if (type === 'TXT' || type === 'SPF') {
        // One space between strings; whitespace inside the quotes is data.
        value = (raw.match(/"(?:\\.|[^"\\])*"|\S+/g) || []).join(' '); subs = [{ value }];
      } else if (type !== 'HTTP') {
        subs = [{ value: raw }];
      }
      // Cloudflare exports its "Auto" TTL as 1; that is not one second.
      recs.push({ type, name, value, subs, ttl: ttl && ttl !== '1' ? ttl : defTtl });
    });
    recs.skipped = skipped;
    return recs;
  }

  // ── List pagination (Sites / Domains / Accounts) ──────────────
  // One shared rows-per-page preference (localStorage `cc-page-size`,
  // default 24), one shared vals builder so the three footers can't drift.
  // Sizes are divisible by 12 so the card grid (2/3/4/6 columns depending on
  // width) always fills its rows; a stored legacy size (25/50/100/250) fails
  // the includes() check below and falls back to the default.
  PAGE_SIZES = [24, 48, 96, 240];

  pageSize() {
    let n = this.state.pageSize;
    if (!n) { try { n = parseInt(localStorage.getItem('cc-page-size'), 10); } catch (e) {} }
    return this.PAGE_SIZES.includes(n) ? n : 24;
  }

  setPageSize(n) {
    try { localStorage.setItem('cc-page-size', String(n)); } catch (e) {}
    // Old page offsets are meaningless at a new size — every list restarts.
    this.setState({ pageSize: n, sitesPage: 1, domPage: 1, accPage: 1 });
  }

  // prefix 'sites'|'dom'|'acc' → the footer's bindings. Page changes scroll
  // the main pane back to the top (clicking Next at the list bottom otherwise
  // strands you there). The footer shows whenever the size choice matters
  // (more rows than the smallest size), not only when there are 2+ pages.
  pagerVals(prefix, stateKey, filteredLen, pageNum, totalPages, noun) {
    const PAGE = this.pageSize();
    const start = (pageNum - 1) * PAGE;
    const end = Math.min(filteredLen, start + PAGE);
    const go = n => { this.setState({ [stateKey]: n }); if (this._mainEl) this._mainEl.scrollTop = 0; };
    return {
      [prefix + 'PageShow']: filteredLen > this.PAGE_SIZES[0],
      [prefix + 'PageLabel']: (filteredLen ? (start + 1).toLocaleString() + '–' + end.toLocaleString() + ' of ' : '')
        + filteredLen.toLocaleString() + ' ' + noun
        + (totalPages > 1 ? ' · page ' + pageNum + ' of ' + totalPages.toLocaleString() : ''),
      [prefix + 'Prev']: () => go(Math.max(1, pageNum - 1)),
      [prefix + 'Next']: () => go(Math.min(totalPages, pageNum + 1)),
      [prefix + 'First']: () => go(1),
      [prefix + 'Last']: () => go(totalPages),
      [prefix + 'PrevBg']: pageNum <= 1 ? 'var(--panel-2)' : 'var(--paper)',
      [prefix + 'NextBg']: pageNum >= totalPages ? 'var(--panel-2)' : 'var(--paper)',
      // First/Last only earn their pixels once Prev/Next stops being enough.
      [prefix + 'EndsShow']: totalPages > 2,
      [prefix + 'Sizes']: this.PAGE_SIZES.map(n => ({ label: String(n),
        fg: n === PAGE ? 'var(--ink)' : 'var(--ink-dim)',
        bg: n === PAGE ? 'var(--panel-2)' : 'transparent',
        pick: () => this.setPageSize(n) }))
    };
  }

  ddOpts(list, cur, key) {
    const nq = this.state.ddQ.trim().toLowerCase();
    return (nq ? list.filter(o => o.toLowerCase().includes(nq)) : list).map(label => ({ label,
      mark: label === cur ? '✓' : '',
      bg: label === cur ? 'var(--brand-soft)' : 'transparent',
      pick: () => this.setState({ [key]: label, ddOpen: '', ddQ: '' }) }));
  }

  // The Escape close-everything patch: every modal dialog's open flag — or the
  // state key its open flag DERIVES from (qsDialog→qsDialogOpen, bpPid→bpOpen,
  // esId→esOpen, plfUid→plfShow, deployConfirm→depOpen, rgHash→rgOpen,
  // toolDlg→th/tl/tm/tnOpen). A NEW dialog must add its key here or Escape
  // won't cancel it. Closing is always a cancel — no dialog saves on close.
  closeAllDialogs() {
    return {
      paletteOpen: false, helpOpen: false, qsDialog: '', bkDialog: '', deployConfirm: '',
      ptoOpen: false, epOpen: false, delOpen: false, rmOpen: false, nsOpen: false, ndOpen: false, naOpen: false,
      zoneOpen: false, nsvOpen: false, ctOpen: false, tpOpen: false, cookOpen: false, cxLogOpen: false, asOpen: false, rsOpen: false, eaOpen: false, edOpen: false, ssetPhpOpen: false, ssetRdOpen: false,
      bpPid: 0, rgHash: '', rgDetail: null, toolDlg: '',
      // Settings
      provDlgOpen: false, recipeDlgOpen: false, defDlgOpen: false, procDlgOpen: false, procEditOpen: false,
      // Terminal schedule + public-recipe confirm
      schedOpen: false, crRecipe: 0,
      // Profile / billing
      sessModalOpen: false, billAddrOpen: false, cardDlgOpen: false, achDlgOpen: false, verifyDlgOpen: false, refDlgOpen: false, adOpen: false,
      // Site detail
      nsuOpen: false, dsuOpen: false, asgOpen: false, edsOpen: false, eeOpen: false,
      aaOpen: false, shareDlgOpen: false, udOpen: false, fmViewOpen: false,
      pmOpen: false, plfUid: 0, esId: 0,
      // Reports / accounts / domains
      repPreviewOpen: false, schedEditOpen: false, transferOpen: false, accRename: false,
      mgSuppOpen: false, mgDeployOpen: false, mgRotOpen: false, mgLogOpen: false,
      ctxMenu: null
    };
  }

  // Dialog dropdowns: position:fixed panel anchored to the toggle's rect, so it
  // overlays instead of pushing content and escapes the dialog's overflow clip
  // (in-flow panels shift the form; absolute ones clip against the scrolling
  // body). Clamped so the ~190px panel never renders past the viewport bottom.
  ddToggleAt(key, e) {
    const r = e.currentTarget.getBoundingClientRect();
    this.setState(st => ({ ddOpen: st.ddOpen === key ? '' : key, ddQ: '',
      ddRect: { top: Math.round(Math.min(r.bottom + 4, Math.max(10, window.innerHeight - 200))),
        left: Math.round(r.left), width: Math.round(r.width) } }));
  }

  // ── New site → "Import from provider" ─────────────────────────
  // Connect sites that ALREADY EXIST at a provider CaptainCore is already
  // connected to. Two real endpoints do the work:
  //   GET  /providers/{id}/remote-sites  → [{remote_id,name,label,status,…}]
  //   POST /providers/{id}/import        → { sites, account_id }
  // The remote-site objects are handed BACK verbatim on import: import_sites()
  // forwards each one to the provider's enrich_imported_site(), which reads
  // provider-specific fields (GridPane needs server_ip + system_user_id) that
  // a trimmed {remote_id,name} payload would drop.
  // Fired from the tab switch and the provider chips — never from compute*,
  // which runs during render and must not kick setState.
  primeImport() {
    if (!this.api || !(window.CC_BOOT && window.CC_BOOT.nonce)) return;
    if (this._nsProviders === undefined) {
      this._nsProviders = null; // loading
      this.api('/providers').then(list => {
        this._nsProviders = (Array.isArray(list) ? list : []).filter(p => p.supports_import);
        const first = this._nsProviders[0];
        if (first && !this.state.nsProvId) this.setState({ nsProvId: String(first.provider_id) });
        else this.setState({ tick: this.state.tick });
        if (first) this.loadRemoteSites(this.state.nsProvId || String(first.provider_id));
      }).catch(() => { this._nsProviders = []; this.setState({ tick: this.state.tick }); });
      return;
    }
    if (this.state.nsProvId) this.loadRemoteSites(this.state.nsProvId);
  }

  loadRemoteSites(providerId) {
    this._nsRemote = this._nsRemote || {};
    if (this._nsRemote[providerId] !== undefined) return;
    this._nsRemote[providerId] = null; // loading
    this.api('/providers/' + providerId + '/remote-sites').then(list => {
      this._nsRemote[providerId] = Array.isArray(list) ? list : [];
      this.setState({ tick: this.state.tick });
    }).catch(() => { this._nsRemote[providerId] = []; this.setState({ tick: this.state.tick }); });
  }

  nsImportSelected() {
    const s = this.state;
    const rows = (this._nsRemote && this._nsRemote[s.nsProvId]) || [];
    return rows.filter(r => s.nsImportSel[String(r.remote_id)]);
  }

  nsImportCta(s) {
    if (s.nsBusy) return 'Importing…';
    const n = this.nsImportSelected().length;
    return n ? 'Import ' + n + ' site' + (n === 1 ? '' : 's') : 'Import sites';
  }

  importProviderSites() {
    const s = this.state;
    const sites = this.nsImportSelected();
    if (!sites.length || s.nsBusy) return;
    if (!s.nsImportAcc) { this.toast('Pick an account for the imported sites', { kind: 'error' }); return; }
    this.setState({ nsBusy: true });
    this.api('/providers/' + s.nsProvId + '/import', { method: 'POST',
      body: { sites, account_id: s.nsImportAcc } }).then(res => {
      this.setState({ nsBusy: false });
      if (!res || res.code || !res.success) { this.toast((res && res.message) || 'Import failed', { kind: 'error' }); return; }
      this.toast(res.message, { kind: res.imported ? 'success' : 'info' });
      // Imported rows only carry a name until `site sync-batch` (queued by
      // import_sites) reports back, but they belong in the fleet immediately.
      this._nsRemote = {};
      this.setState({ nsOpen: false, nsImportSel: {} });
      if (this.hydrate) this.hydrate();
    }).catch(() => { this.setState({ nsBusy: false }); this.toast('Import failed', { kind: 'error' }); });
  }

  computeNsImport(s, isOp) {
    // Operator-only: importing assigns sites to accounts and bills them.
    if (!isOp) return { nsImportShow: false, nsProvRows: [], nsRemote: [], nsImportAccName: '' };
    const providers = this._nsProviders;
    const list = Array.isArray(providers) ? providers : [];
    const provId = s.nsProvId || (list[0] && String(list[0].provider_id)) || '';
    const rows = (this._nsRemote && this._nsRemote[provId]);
    const loading = providers === null || rows === null;
    // Anything already in the fleet under this provider's site id can't be
    // imported twice — import_sites() skips them, so say so up front.
    const connected = new Set(this.FLEET.map(f => String(f.providerSiteId)).filter(Boolean));
    const q = (s.nsRemoteQ || '').trim().toLowerCase();
    const all = Array.isArray(rows) ? rows : [];
    const matched = q ? all.filter(r => String(r.name || '').toLowerCase().includes(q)) : all;
    const CAP = 60;
    const selCount = this.nsImportSelected().length;
    const acc = this.ACCOUNTS.find(a => a.id === String(s.nsImportAcc));
    return {
      nsImportShow: true,
      nsProvRows: list.map(p => ({
        label: p.name,
        bg: String(p.provider_id) === String(provId) ? 'var(--brand-soft)' : 'var(--paper)',
        fg: String(p.provider_id) === String(provId) ? 'var(--brand-ink)' : 'var(--ink-dim)',
        bd: String(p.provider_id) === String(provId) ? 'var(--brand)' : 'var(--rule)',
        go: () => { this.setState({ nsProvId: String(p.provider_id), nsImportSel: {}, nsRemoteQ: '' });
          setTimeout(() => this.loadRemoteSites(String(p.provider_id)), 0); }
      })),
      nsProvEmpty: !loading && list.length === 0,
      nsRemoteLoading: loading,
      nsRemoteQ: s.nsRemoteQ || '', onNsRemoteQ: e => this.setState({ nsRemoteQ: e.target.value }),
      nsRemote: matched.slice(0, CAP).map(r => {
        const id = String(r.remote_id);
        const already = connected.has(id);
        const on = !!s.nsImportSel[id];
        return {
          name: r.name || r.label || id,
          size: already ? 'Already connected' : (r.status || ''),
          sizeFg: already ? 'var(--ok)' : 'var(--ink-dim)',
          op: already ? '.45' : '1',
          check: already ? '✓' : on ? '✓' : '',
          checkBg: already ? 'var(--ok)' : on ? 'var(--brand)' : 'var(--paper)',
          toggle: () => { if (already) return;
            this.setState(st => ({ nsImportSel: { ...st.nsImportSel, [id]: !st.nsImportSel[id] } })); }
        };
      }),
      nsRemoteEmpty: !loading && matched.length === 0,
      nsRemoteCount: loading ? 'Loading sites…'
        : matched.length + ' site' + (matched.length === 1 ? '' : 's')
          + (matched.length > CAP ? ' · showing first ' + CAP + ', search to narrow' : '')
          + (selCount ? ' · ' + selCount + ' selected' : ''),
      nsImportAccName: acc ? acc.name : 'Pick an account…',
      ddNsImpAccOpen: s.ddOpen === 'nsImpAcc',
      ddToggleNsImpAcc: e => this.ddToggleAt('nsImpAcc', e),
      ddNsImpAccOpts: (() => { const aq = this.state.ddQ.trim().toLowerCase();
        return this.ACCOUNTS.filter(a => !aq || a.name.toLowerCase().includes(aq)).slice(0, 50)
          .map(a => ({ label: a.name, mark: String(s.nsImportAcc) === a.id ? '✓' : '',
            bg: String(s.nsImportAcc) === a.id ? 'var(--brand-soft)' : 'transparent',
            pick: () => this.setState({ nsImportAcc: a.id, ddOpen: '', ddQ: '' }) })); })()
    };
  }

  // v1 parity (showNewSiteKinsta): only administrators check the Kinsta API key
  // on dialog open; customers never see the check.
  verifyNsProvider(isOp, providerId) {
    if (!isOp || !this.api || !(window.CC_BOOT && window.CC_BOOT.nonce)) { this.setState({ nsVerify: 'ok' }); return; }
    this.setState({ nsVerify: 'checking' });
    this.api('/providers/' + (providerId || this.state.nsProviderId || NS_KINSTA_PROVIDER) + '/verify')
      .then(ok => this.setState({ nsVerify: ok ? 'ok' : 'outdated' }))
      .catch(() => this.setState({ nsVerify: 'outdated' }));
  }

  // Kinsta provider connections for the New-site dialog — v1's Hosting
  // Provider select. The house connection plus any kinsta provider rows the
  // caller can use (/providers is self-scoped for customers, so an agency
  // with its own Kinsta company sees theirs; everyone else just gets ours).
  loadNsProviders() {
    if (this._nsProvList || this._nsProvLoading || !window.CC_BOOT) return;
    this._nsProvLoading = true;
    const house = { id: String(NS_KINSTA_PROVIDER), label: (window.CC_BOOT && window.CC_BOOT.name) || 'Anchor Hosting' };
    this.api('/providers').then(rows => {
      this._nsProvLoading = false;
      const opts = [house];
      (Array.isArray(rows) ? rows : []).forEach(p => {
        if ((p.provider || '').toLowerCase() === 'kinsta' && String(p.provider_id) !== house.id) {
          opts.push({ id: String(p.provider_id), label: p.name || ('Provider ' + p.provider_id) });
        }
      });
      this._nsProvList = opts;
      this.setState({});
    }).catch(() => { this._nsProvLoading = false; this._nsProvList = [house]; });
  }

  // Real Kinsta site creation — v1's newKinstaSite payload verbatim:
  // POST /providers/kinsta/new-site { site } → queues a ProviderAction and
  // returns the Kinsta operation_id (or { errors: [] } from validation).
  // New site › Connect manually → POST /sites (v1 dialog_new_site contract:
  // Site::create wants name, an alnum slug ≥3 chars, and a production env with
  // address/username/protocol/port; a staging env with an empty address is
  // dropped server-side). Offload/env-vars are post-connect per the form note.
  submitManualSite() {
    const st = this.state;
    const name = (st.nsName || '').trim();
    const addr = (st.nsAddr || '').trim();
    const user = (st.nsUser || '').trim();
    const port = (st.nsPort || '22').trim();
    const home = (st.nsHome || '').trim();
    if (!name || !addr || !user) { this.toast('Site name, server address and user are required', { kind: 'error' }); return; }
    if (!/^\d+$/.test(port)) { this.toast('Port must be a number', { kind: 'error' }); return; }
    const slug = name.toLowerCase().replace(/\.[a-z]+$/, '').replace(/[^a-z0-9]/g, '');
    if (slug.length < 3) { this.toast('Could not derive a site slug (3+ letters or digits) from the name', { kind: 'error' }); return; }
    const mkEnv = (env, monitor) => ({ environment: env, site: slug, address: addr, username: user,
      password: st.nsPass || '', protocol: st.nsProto || 'sftp', port, home_directory: home,
      monitor_enabled: monitor, updates_enabled: '1', offload_enabled: false,
      offload_provider: '', offload_access_key: '', offload_secret_key: '', offload_bucket: '', offload_path: '' });
    const envs = [mkEnv('Production', '1')];
    if (st.nsEnvs === 'Production + Staging') envs.push(mkEnv('Staging', '0'));
    const site = { name, site: slug, provider: '', domain: '', key: '', environment_vars: [],
      account_id: st.nsBillingId || st.nsCustomerId || (st.nsShared && st.nsShared[0]) || '',
      shared_with: st.nsShared || [], environments: envs };
    const tid = this.toast('Connecting ' + name + '…', { kind: 'loading' });
    this.api('/sites', { method: 'POST', body: { site } }).then(res => {
      if (res && res.errors && res.errors.length) { this.updateToast(tid, res.errors[0], { kind: 'error' }); return; }
      this.updateToast(tid, name + ' connected', { kind: 'success' });
      this.setState({ nsOpen: false, nsName: '', nsAddr: '', nsUser: '', nsPass: '', nsHome: '', nsShared: [], nsCustomerId: '', nsBillingId: '' });
      if (res && res.site_id) this.openSite(res.site_id);
    }).catch(() => this.updateToast(tid, 'Could not create the site', { kind: 'error' }));
  }

  createKinstaSite() {
    const st = this.state;
    const name = st.nsName.trim();
    const domain = st.nsDomain.trim().toLowerCase().replace(/^[a-z]+:\/\//, '').replace(/[/?#].*$/, '') || name;
    const cloning = st.nsStart === 'clone' && this.nsCloneSources(st).length > 0;
    const errors = [];
    if (!name) errors.push('Enter a web address or a name for the site');
    else if (name.length < 5 || name.length > 32) errors.push('Site names need 5 to 32 characters');
    if (cloning && st.nsClone.startsWith('None')) errors.push('Choose the site to copy, or start from a fresh WordPress install');
    if ((st.nsNotes || '').length > 2000) errors.push('Notes can be at most 2,000 characters');
    const isOp = ((window.CC_BOOT && window.CC_BOOT.dcRole) || this.props.role || 'operator') === 'operator';
    if (!isOp && !this.nsAccountId(st, false)) errors.push('Your accounts are still loading. Give it a moment and try again.');
    if (errors.length) { this.setState({ nsErrors: errors }); return; }
    const cloneSrc = !cloning || st.nsClone.startsWith('None') ? null : this.FLEET.find(f => f.name === st.nsClone);
    const site = {
      name, domain,
      clone_site_id: cloneSrc ? String(cloneSrc.providerSiteId) : '',
      // Kinsta's plain site: no WordPress installed.
      start: !cloning && st.nsStart === 'empty' ? 'empty' : '',
      provider_id: String(st.nsProviderId || NS_KINSTA_PROVIDER),
      datacenter: (NS_DATACENTERS.find(d => d.title === st.nsDc) || {}).value || 'us-ashburn-1',
      // run() reads shared_with via array_column(…, "account_id") — send objects.
      shared_with: st.nsShared.map(id => ({ account_id: id })),
      account_id: this.nsAccountId(st, isOp),
      customer_id: st.nsCustomerId || '',
      // Emailed to the team when set (never stored on the provider action).
      notes: (st.nsNotes || '').trim()
    };
    this.setState({ nsBusy: true, nsErrors: [] });
    this.api('/providers/kinsta/new-site', { method: 'POST', body: { site } }).then(res => {
      if (res && res.errors && res.errors.length) { this.setState({ nsErrors: res.errors, nsBusy: false }); return; }
      // Refused by the host (a WP_Error carrying its own words, e.g. Kinsta's
      // "Site creation is temporarily down"): keep the dialog open and say why.
      if (!res || res.code || !res.operation_id) {
        this.setState({ nsErrors: [(res && res.message) || 'Kinsta did not accept the request. Nothing was created.'], nsBusy: false });
        return;
      }
      this.toast(`${name} is on its way. It shows up in your sites in a few minutes.`, { kind: 'success' });
      this.setState({ nsOpen: false, nsBusy: false, nsName: '', nsDomain: '', nsNotes: '', nsNameTouched: false,
        nsClone: 'None (fresh install)', nsStart: 'fresh', nsShared: [], nsCustomerId: '', nsBillingId: '' });
      // Progress tracking: a manual dock job (no daemon token — finished by
      // nsProgressDone) that pollProviderActions streams provisioning steps
      // into. expand opens the console so the remote API progress is visible.
      const jobId = this.startJob({ label: 'new-site', target: name + ' · Kinsta ' + st.nsDc, command: 'new-site', expand: true });
      const job = this._jobObjs[jobId];
      job.stream.push('Kinsta accepted the request' + (site.clone_site_id ? ' — cloning from ' + st.nsClone : '') + '.');
      // The server creates the customer account up front when none was
      // picked; refresh the account list so DNS and share pickers offer it now.
      if (res && res.customer_id) {
        job.stream.push('Created account ' + res.customer_name + ' (#' + res.customer_id + ') for the site.');
        if (this.reloadAccounts) this.reloadAccounts();
      }
      job.stream.push('Waiting for the Kinsta operation to start…');
      this._nsJobs = this._nsJobs || {};
      this._nsJobs[name] = jobId;
      this.pollProviderActions();
    }).catch(() => this.setState({ nsBusy: false, nsErrors: ['Request failed — try again'] }));
  }

  // v1 parity (checkProviderActions/runProviderActions): the BROWSER drives a
  // queued provider action — /provider-actions/check every 10s flips finished
  // Kinsta operations to "waiting", then GET …/{id}/run executes the next
  // server-side step (create the CaptainCore site record w/ accounts, disable
  // edge caching, image optimization, final sync). Without this poll the
  // provisioning chain never advances. Runs sequentially; a "waiting" action
  // that leaves the active list after run() is finished → toast + rehydrate.
  pollProviderActions() {
    if (!this.api || !(window.CC_BOOT && window.CC_BOOT.nonce)) return;
    if (this._paTimer) { clearTimeout(this._paTimer); this._paTimer = null; }
    this.api('/provider-actions/check').then(list => {
      list = Array.isArray(list) ? list : [];
      // Console progress for new-site chains: one dock-job line per state
      // change, and a wrap-up for any tracked chain that left the queue.
      const nsRows = list.filter(a => (a.action || {}).command === 'new-site');
      nsRows.forEach(a => this.nsProgress(a));
      const nsNames = new Set(nsRows.map(a => (a.action || {}).name));
      Object.keys(this._nsJobs || {}).forEach(n => { if (!nsNames.has(n)) this.nsProgressGone(n); });
      // Staging builds (Pull to staging, Create staging) stream the same way.
      const stgRows = list.filter(a => (a.action || {}).command === 'deploy-to-staging');
      stgRows.forEach(a => this.stgProgress(a));
      const stgIds = new Set(stgRows.map(a => String((a.action || {}).site_id)));
      Object.keys(this._stgJobs || {}).forEach(id => { if (!stgIds.has(id)) this.stgProgressGone(id); });
      const swapRows = list.filter(a => (a.action || {}).command === 'swap-environments');
      swapRows.forEach(a => this.swapProgress(a));
      const swapIds = new Set(swapRows.map(a => String((a.action || {}).site_id)));
      Object.keys(this._swapJobs || {}).forEach(id => { if (!swapIds.has(id)) this.swapProgressGone(id); });
      const chain = list.filter(a => a.status === 'waiting').reduce((p, a) => p.then(() =>
        this.api('/provider-actions/' + a.provider_action_id + '/run').then(active => {
          const act = a.action || {};
          const activeList = Array.isArray(active) ? active : [];
          const still = activeList.some(x => x.provider_action_id === a.provider_action_id);
          // run() advanced the chain — report the fresh step right away
          // instead of waiting out the next 10s poll.
          activeList.filter(x => (x.action || {}).command === 'new-site').forEach(x => this.nsProgress(x));
          if (!still && act.command === 'new-site') {
            const dcTitle = (NS_DATACENTERS.find(d => d.value === act.datacenter) || {}).title || act.datacenter;
            this.toast(`New site ${act.name} created at Kinsta's ${dcTitle} datacenter`, { kind: 'success' });
            this.nsProgressDone(act.name, dcTitle);
            if (this.hydrate) this.hydrate();
            if (this.loadHomeActivity) this.loadHomeActivity();
          }
          // The deploy-to-staging chain's last step links the new environment
          // server-side (connect_staging), so the open site detail is stale.
          if (!still && act.command === 'deploy-to-staging') {
            this.toast(`Staging environment ready for ${act.name}`, { kind: 'success' });
            this.stgProgressDone(act.site_id);
            if (this._detail && String(this._detail.siteId) === String(act.site_id) && this.reloadSiteDetail) this.reloadSiteDetail();
            // Legacy parity (syncSiteEnvironment): pull the new environment's
            // stats/inventory right away so the Staging tab isn't empty.
            this.syncDeployedEnv(act.site_id, 'Staging', act.name);
          }
          // Both environments changed, so both get a fresh sync.
          if (!still && act.command === 'swap-environments') {
            this.toast(`Swapped staging and production on ${act.name}`, { kind: 'success' });
            this.swapProgressDone(act.site_id);
            if (this._detail && String(this._detail.siteId) === String(act.site_id) && this.reloadSiteDetail) this.reloadSiteDetail();
            this.syncDeployedEnv(act.site_id, 'Production', act.name);
            this.syncDeployedEnv(act.site_id, 'Staging', act.name);
          }
          // A push resumed after a reload finishes here instead of in the
          // tab's trackProviderOp, which syncs the ones it is tracking itself.
          if (!still && act.command === 'push_environment' && !(this._trackedOps || {})[a.provider_key]) {
            this.syncDeployedEnv(act.target_site_id, act.target_environment, act.target_name);
          }
        }).catch(() => {})), Promise.resolve());
      chain.then(() => { if (list.length) this._paTimer = setTimeout(() => this.pollProviderActions(), 10000); });
    }).catch(() => {});
  }

  // A deploy overwrites the target environment, but the Manager keeps its
  // pre-deploy plugins, themes and core version until the next sync. Pull
  // fresh data now and refresh the open detail once it lands.
  syncDeployedEnv(siteId, environment, name) {
    if (!siteId || !environment || !this.startJob) return;
    const reload = () => { if (this._detail && String(this._detail.siteId) === String(siteId) && this.reloadSiteDetail) this.reloadSiteDetail(); };
    this.startJob({
      label: 'sync-data', target: (name || '') + ' · ' + environment, command: 'syncSite', siteId,
      dispatch: () => this.api('/sites/' + siteId + '/' + String(environment).toLowerCase() + '/sync/data'),
      onFinish: reload
    });
  }

  // ── New-site provisioning progress (console) ──────────────────
  // One dock-job line per state change of the provider-action chain. Jobs are
  // keyed by site name on this._nsJobs (createKinstaSite seeds one; a chain
  // resumed after a reload recreates its row here, mini-mode). The action's
  // `step` field names the remote API call currently being tracked.
  nsProgress(a) {
    const act = a.action || {};
    const name = act.name || 'site';
    this._nsJobs = this._nsJobs || {};
    this._jobObjs = this._jobObjs || {};
    let jobId = this._nsJobs[name];
    let job = jobId && this._jobObjs[jobId];
    if (!job) {
      jobId = this.startJob({ label: 'new-site', target: name + ' · Kinsta', command: 'new-site' });
      job = this._jobObjs[jobId];
      this._nsJobs[name] = jobId;
      job.stream.push('Resumed tracking — provisioning already underway.');
    }
    if (a.provider_action_id) job._paId = a.provider_action_id; // for nsProgressGone's failure lookup
    const key = (a.status || '') + '|' + (act.step || '') + '|' + (a.provider_key || '');
    if (job._paKey === key) return; // nothing changed since the last poll
    job._paKey = key;
    if (a.status === 'started') {
      const labels = {
        '': 'Kinsta is building the WordPress install (operation ' + (a.provider_key || 'queued') + ')…',
        disable_edge_caching: 'Site record created in CaptainCore — disabling edge caching at Kinsta…',
        set_image_optimization: 'Enabling lossless image optimization at Kinsta…'
      };
      job.stream.push(labels[act.step || ''] || ('Waiting on Kinsta operation ' + (a.provider_key || '') + '…'));
    }
    if (a.status === 'waiting') job.stream.push('✓ Kinsta operation complete — running the next provisioning step…');
    this.patchJob(job.id, st => ({ pct: Math.min(90, (st.pct || 6) + 8) }));
  }

  nsProgressDone(name, dcTitle) {
    const jobId = (this._nsJobs || {})[name];
    const job = jobId && this._jobObjs ? this._jobObjs[jobId] : null;
    delete (this._nsJobs || {})[name];
    if (!job) return;
    job.stream.push('✓ ' + name + " provisioned at Kinsta's " + dcTitle + ' datacenter. Site data sync is running in the background.');
    this.finishJob(job, 'done');
  }

  // Staging-build progress (the deploy-to-staging chain): one dock line per
  // state change, like nsProgress. Jobs are keyed by site id on
  // this._stgJobs; trackStagingBuild seeds one, and a build resumed after a
  // reload gets its own row. The bar creeps each poll so a long clone
  // visibly stays alive.
  stgProgress(a) {
    const act = a.action || {};
    const id = String(act.site_id || '');
    if (!id) return;
    this._stgJobs = this._stgJobs || {};
    this._jobObjs = this._jobObjs || {};
    let job = this._jobObjs[this._stgJobs[id]];
    if (!job) {
      const jobId = this.startJob({ label: 'deploy', target: 'production → staging on ' + (act.name || 'site'), command: 'push', siteId: act.site_id });
      job = this._jobObjs[jobId];
      this._stgJobs[id] = jobId;
      job.stream.push('Resumed tracking — the staging build is already underway.');
    }
    this.patchJob(job.id, st => ({ pct: Math.min(90, (st.pct || 6) + 2) }));
    if (a.provider_action_id) job._paId = a.provider_action_id; // for stgProgressGone's failure lookup
    const key = (a.status || '') + '|' + (act.step || '') + '|' + (a.provider_key || '');
    if (job._paKey === key) return;
    job._paKey = key;
    const backup = String(act.step) === '1';
    if (a.status === 'started') job.stream.push(backup
      ? 'Kinsta is backing up production (operation ' + a.provider_key + ')…'
      : 'Kinsta is ' + (act.environment_staging_id ? 'restoring that backup into staging' : 'building the staging environment') + ' (operation ' + a.provider_key + ')…');
    if (a.status === 'waiting') job.stream.push('✓ Kinsta operation complete — ' + (backup ? 'starting the restore into staging…' : 'linking the staging environment…'));
  }

  stgProgressDone(siteId) {
    const id = String(siteId || '');
    const job = this._jobObjs && this._jobObjs[(this._stgJobs || {})[id]];
    delete (this._stgJobs || {})[id];
    if (!job) return;
    job.stream.push('✓ Staging environment linked. Its data sync is running as its own job.');
    this.finishJob(job, 'done');
  }

  // Same as nsProgressGone: the chain left the queue without this browser
  // running its last step (another session did, or the server failed it).
  stgProgressGone(siteId) {
    const id = String(siteId || '');
    const job = this._jobObjs && this._jobObjs[(this._stgJobs || {})[id]];
    delete (this._stgJobs || {})[id];
    if (!job) return;
    this.paGone(job, 'The staging build', "The staging build left the queue (finished in another session). Check the site's environments.");
  }

  // A provider action left the queue without this browser running its last
  // step. A failed row carries the host's reason (ProviderAction check()
  // stores it as action.error): show it in the job and as an error toast so a
  // failure at Kinsta is never mistaken for "finished elsewhere".
  paGone(job, what, okLine) {
    const fail = (why) => {
      job.stream.push('Error: ' + why);
      this.finishJob(job, 'error');
      this.toast(what + ' failed: ' + why, { kind: 'error' });
    };
    if (!job._paId) { job.stream.push(okLine); this.finishJob(job, 'done'); return; }
    this.api('/provider-actions/' + job._paId).then(row => {
      if (row && row.status === 'failed') { fail((row.action || {}).error || 'Kinsta reported a failure without a reason.'); return; }
      job.stream.push(okLine);
      this.finishJob(job, 'done');
    }).catch(() => {
      job.stream.push(okLine.replace(' (finished in another session)', ' (finished elsewhere or failed; could not check which)'));
      this.finishJob(job, 'done');
    });
  }

  // Swap progress (the swap-environments chain): step 1 is the push of
  // staging over production, step 2 the restore of production's pre-push
  // backup into staging. Keyed by site id on this._swapJobs like _stgJobs.
  swapProgress(a) {
    const act = a.action || {};
    const id = String(act.site_id || '');
    if (!id) return;
    this._swapJobs = this._swapJobs || {};
    this._jobObjs = this._jobObjs || {};
    let job = this._jobObjs[this._swapJobs[id]];
    if (!job) {
      const jobId = this.startJob({ label: 'deploy', target: 'staging ⇄ production on ' + (act.name || 'site'), command: 'push', siteId: act.site_id });
      job = this._jobObjs[jobId];
      this._swapJobs[id] = jobId;
      job.stream.push('Resumed tracking — the swap is already underway.');
    }
    job._paId = a.provider_action_id;
    this.patchJob(job.id, st => ({ pct: Math.min(90, (st.pct || 6) + 2) }));
    const key = (a.status || '') + '|' + (act.step || '') + '|' + (a.provider_key || '') + '|' + (act.backup_attempts || '');
    if (job._paKey === key) return;
    job._paKey = key;
    const push = String(act.step) === '1';
    if (a.status === 'started') job.stream.push(push
      ? 'Kinsta is backing up production and pushing staging over it (operation ' + a.provider_key + ')…'
      : 'Kinsta is restoring the pre-push copy of production into staging (operation ' + a.provider_key + ')…');
    if (a.status === 'waiting') job.stream.push(push
      ? (act.backup_attempts ? 'Waiting for Kinsta to list the pre-push backup of production…' : '✓ Staging is live on production — restoring the old production into staging…')
      : '✓ Restore complete — wrapping up…');
  }

  swapProgressDone(siteId) {
    const id = String(siteId || '');
    const job = this._jobObjs && this._jobObjs[(this._swapJobs || {})[id]];
    delete (this._swapJobs || {})[id];
    if (!job) return;
    job.stream.push('✓ Staging and production swapped. Both environments are syncing as their own jobs.');
    this.finishJob(job, 'done');
  }

  // Gone without this browser running the last step: finished in another
  // session, or failed. A failed row carries the reason, so look it up.
  swapProgressGone(siteId) {
    const id = String(siteId || '');
    const job = this._jobObjs && this._jobObjs[(this._swapJobs || {})[id]];
    delete (this._swapJobs || {})[id];
    if (!job) return;
    if (!job._paId) { job.stream.push('The swap left the queue. Check both environments.'); this.finishJob(job, 'done'); return; }
    this.api('/provider-actions/' + job._paId).then(row => {
      if (row && row.status === 'failed') {
        job.stream.push('Error: ' + ((row.action || {}).error || 'The swap failed at Kinsta.'));
        this.finishJob(job, 'error');
        return;
      }
      job.stream.push('The swap left the queue (finished in another session). Check both environments.');
      this.finishJob(job, 'done');
    }).catch(() => {
      job.stream.push('The swap left the queue (finished elsewhere or marked failed by the server). Check both environments.');
      this.finishJob(job, 'done');
    });
  }

  // The action left the queue without this browser running its final step —
  // another session finished it, or the server marked it failed after repeated
  // provider errors. Say so rather than leaving the job spinning forever.
  nsProgressGone(name) {
    const jobId = (this._nsJobs || {})[name];
    const job = jobId && this._jobObjs ? this._jobObjs[jobId] : null;
    delete (this._nsJobs || {})[name];
    if (!job) return;
    this.paGone(job, 'Creating ' + name, 'The provisioning action left the queue (finished in another session). Check Sites for ' + name + '.');
  }

  openDomain(id) {
    id = String(id);
    this.setState({ route: 'domain', domainId: id, domTab: 'dns', paletteOpen: false,
      dnsRecs: this.DNS_RECS.map(r => ({ ...r })), dnsDirty: false,
      fwds: this.FWDS.map(f => ({ ...f })), fwdAlias: '', fwdDest: '',
      reg: { auto: true, lock: true, priv: true } });
  }

  computeDomains(s, isOp) {
    const base = s.domList || this.DOMAINS;
    const list = isOp ? base : base.filter(d => d.owned);
    const nq = s.dq.trim().toLowerCase();
    const DOM_COLS = [
      { label: 'Domain', k: 'name', val: d => (d.name || '').toLowerCase() },
      { label: 'Registrar', k: 'registrar', val: d => d.registrar || '' },
      { label: 'DNS', k: 'dns', val: d => d.dns ? 1 : 0 },
      { label: 'Email forwarding', k: 'forwarding', val: d => d.forwarding ? 1 : 0 },
      // "Site notifications" = the bundled Mailgun sending zone (mg.domain)
      // exists — the zone WP transactional email rides on.
      { label: 'Site notifications', k: 'sending', val: d => d.sending ? 1 : 0 }
    ];
    const filtered = this.sortRows('domSort', DOM_COLS, list.filter(d => !nq || d.name.includes(nq) || d.account.toLowerCase().includes(nq)));
    // Pagination (same as Sites — thousands of rows janks every re-render).
    const PAGE = this.pageSize();
    const totalPages = Math.max(1, Math.ceil(filtered.length / PAGE));
    const pageNum = Math.min(Math.max(1, s.domPage || 1), totalPages);
    const pageRows = filtered.slice((pageNum - 1) * PAGE, (pageNum - 1) * PAGE + PAGE);
    // Shimmer rows while hydrating (same gate as sitesSkel).
    const domSkel = !!window.CC_BOOT && !this._hydrated;
    return {
      domSkelRows: domSkel ? Array.from({ length: 6 }, () => ({})) : [],
      domCount: domSkel ? 'Loading domains…' : filtered.length + ' domains',
      ...this.pagerVals('dom', 'domPage', filtered.length, pageNum, totalPages, 'domains'),
      ...(s.route === 'domains' ? { screenSub: domSkel ? 'Loading domains…' : filtered.length + ' domains', screenSubDisplay: 'inline-block' } : {}),
      dq: s.dq, onDq: e => this.setState({ dq: e.target.value, domPage: 1 }),
      openNewDomain: () => { const patch = { ndOpen: true };
        // Same fixture-default reseed as openNewSite: the demo account string
        // otherwise shows as the selected value after hydration.
        if (this._hydrated && !this.ACCOUNTS.find(a => a.name === this.state.ndAcc)) {
          patch.ndAcc = this.ACCOUNTS.length === 1 ? this.ACCOUNTS[0].name : 'Select an account…';
        }
        this.setState(patch); },
      closeNd: () => this.setState({ ndOpen: false }),
      ndOpen: s.ndOpen,
      ndName: s.ndName, onNdName: e => this.setState({ ndName: e.target.value }),
      ndAcc: s.ndAcc,
      ddNdAccOpen: s.ddOpen === 'ndAcc',
      ddToggleNdAcc: () => this.setState(st => ({ ddOpen: st.ddOpen === 'ndAcc' ? '' : 'ndAcc', ddQ: '' })),
      ddNdAccOpts: this.ddOpts(this.ACCOUNTS.map(a => a.name), s.ndAcc, 'ndAcc'),
      // Customers attach a domain to one of their WEBSITES — the server
      // requires site_id for non-admins and pivots the domain to that site's
      // customer account. Operators keep the account picker.
      ndShowAcc: isOp, ndShowSite: !isOp,
      ndSite: s.ndSite || 'Select a website…',
      ddNdSiteOpen: s.ddOpen === 'ndSite',
      ddToggleNdSite: () => this.setState(st => ({ ddOpen: st.ddOpen === 'ndSite' ? '' : 'ndSite', ddQ: '' })),
      ddNdSiteOpts: this.ddOpts(this.FLEET.map(f => f.name), s.ndSite, 'ndSite'),
      ndZoneBg: s.ndZone ? 'var(--brand)' : 'var(--rule)',
      ndZoneJust: s.ndZone ? 'flex-end' : 'flex-start',
      ndZoneLabel: s.ndZone ? 'On — records editable here' : 'Off — DNS stays external',
      ndZoneFlip: () => this.setState(st => ({ ndZone: !st.ndZone })),
      ndCreate: () => { const v = this.state.ndName.trim().toLowerCase(); if (!v) return;
        if (this._hydrated) {
          const acc = this.ACCOUNTS.find(a => a.name === this.state.ndAcc);
          const siteRow = !isOp ? this.FLEET.find(f => f.name === this.state.ndSite) : null;
          if (!isOp && !siteRow) { this.toast('Pick the website this domain belongs to.', { kind: 'info' }); return; }
          if (isOp && !acc) { this.toast('Pick the account this domain belongs to.', { kind: 'info' }); return; }
          const tid = this.toast('Adding ' + v + '…', { kind: 'loading' });
          this.api('/domains', { method: 'POST', body: { name: v, account_id: acc ? acc.id : '',
            ...(siteRow ? { site_id: siteRow.id } : {}), create_dns_zone: !!this.state.ndZone } })
            .then(res => {
              // Surface server-side rejections ({errors:[…]} or WP_Error) —
              // these used to vanish into console.warn, reading as "nothing
              // happened" (the Launch Kits report).
              if (res && (res.code || (res.errors && res.errors.length))) {
                this.updateToast(tid, String((res.errors && res.errors[0]) || res.message || 'Could not add the domain.'), { kind: 'error' }); return; }
              this.updateToast(tid, v + ' added', { kind: 'success' });
              this.setState({ ndOpen: false, ndName: '' });
              this.api('/domains/').then(domains => {
                // Keep the registrar mapping in sync with data.js hydrate.
                const rBrand = (window.CC_BOOT && window.CC_BOOT.name) || 'Anchor Hosting';
                this.DOMAINS = (Array.isArray(domains) ? domains : []).map(x => ({ id: String(x.domain_id), name: x.name,
                  account: '', registrar: x.provider_id ? (isOp && x.provider ? x.provider : rBrand) : 'External',
                  providerId: x.provider_id || '', dns: !!x.remote_id,
                  forwarding: !!x.forwarding, sending: !!x.sending, expires: '—', auto: null, owned: true }));
                this.setState({});
              }).catch(() => {});
            }).catch(() => this.updateToast(tid, 'Could not add the domain.', { kind: 'error' }));
          return;
        }
        this.setState(st => ({ domList: [{ id: 'd' + Date.now(), name: v, account: st.ndAcc, registrar: 'Hover', dns: st.ndZone, expires: 'Jul 2027', auto: true, owned: true }, ...(st.domList || this.DOMAINS)], ndOpen: false, ndName: '' }));
        this.runJob('domain-create', v + (this.state.ndZone ? ' + DNS zone' : '')); },
      domCols: this.mkSortCols('domSort', DOM_COLS),
      domRows: pageRows.map(d => ({ ...d,
        dnsLabel: d.dns ? 'Active' : '—', dnsFg: d.dns ? 'var(--ok)' : 'var(--ink-dim)',
        fwdLabel: d.forwarding ? 'Active' : '—', fwdFg: d.forwarding ? 'var(--ok)' : 'var(--ink-dim)',
        sndLabel: d.sending ? 'Active' : '—', sndFg: d.sending ? 'var(--ok)' : 'var(--ink-dim)',
        expFg: d.warn ? 'var(--bad)' : 'var(--ink)',
        autoLabel: d.auto === null ? '—' : d.auto ? 'On' : 'Off',
        autoFg: d.auto === false ? 'var(--warn)' : 'var(--ink-dim)',
        open: () => this.openDomain(d.id),
        ctx: (e) => this.openCtxMenu(e, [
          { label: 'Open domain', act: () => this.openDomain(d.id) },
          { label: 'Visit site ↗', act: () => window.open('https://' + d.name, '_blank') },
          { label: 'Copy domain', act: () => this.ctxCopy(d.name, 'domain') },
          ...(isOp ? [{ label: 'Delete domain…', danger: true, act: () => this.deleteDomain(d.id, d.name) }] : [])
        ]) }))
    };
  }

  computeDomain(s) {
    const domBase = s.domList || this.DOMAINS;
    const d = domBase.find(x => x.id === s.domainId) || domBase[0]
      || { id: '', name: '', account: '', registrar: '', dns: false, expires: '—', auto: null, owned: true };
    const tabs = [['dns', 'DNS'], ['registrar', 'Registrar'], ['forwarding', 'Email forwarding'], ['sending', 'Sending']].map(([id, label]) => ({ label,
      fg: s.domTab === id ? 'var(--ink)' : 'var(--ink-dim)',
      bg: s.domTab === id ? 'var(--panel-2)' : 'transparent',
      go: () => this.setState({ domTab: id }) }));
    const zoneRecs = s.zoneOpen ? this.parseZone(s.zoneText, d.name) : [];
    const zoneSkip = Object.entries((zoneRecs.skipped || []).reduce((m, t) => ({ ...m, [t]: (m[t] || 0) + 1 }), {}));
    const zoneSkipText = zoneSkip.length ? 'skipped ' + zoneSkip.map(([t, n]) => n + ' ' + t).join(', ') : '';
    const ct = s.contact || { Name: 'Sarah Whitfield', Organization: 'Bloom & Branch LLC', Email: 'sarah@bloomandbranch.com', Phone: '+1 (717) 555-0164', Address: '412 Larkspur Lane', 'City / State': 'Lancaster, PA 17601', Country: 'United States' };
    const mkTog = (key, label) => ({ label,
      bg: s.reg[key] ? 'var(--brand)' : 'var(--rule)',
      just: s.reg[key] ? 'flex-end' : 'flex-start',
      state: s.reg[key] ? 'On' : 'Off',
      flip: () => this.setState(st => ({ reg: { ...st.reg, [key]: !st.reg[key] } })) });
    const fwdRows = (s.fwds || []).map(f => ({ ...f, aliasFull: (f.alias === '*' ? 'anything' : f.alias) + '@' + d.name,
      stFg: f.status === 'Verified' ? 'var(--ok)' : f.status === 'Catch-all' ? 'var(--ink-dim)' : 'var(--warn)',
      editing: s.fwdEdit === f.uid, notEditing: s.fwdEdit !== f.uid,
      startEdit: () => this.setState({ fwdEdit: f.uid, fwdEA: f.alias, fwdED: f.dest }),
      del: () => this.setState(st => ({ fwds: st.fwds.filter(x => x.uid !== f.uid) })) }));
    const mgRecs = this.MG_RECS.map(r => ({ ...r, host: r.host + '.' + d.name,
      stLabel: r.ok ? 'Verified' : 'Pending', stFg: r.ok ? 'var(--ok)' : 'var(--warn)', pending: !r.ok,
      verify: () => this.runJob('mailgun-verify', r.host + '.' + d.name) }));
    return {
      domName: d.name,
      domStatus: (d.dns ? 'DNS active · ' : 'DNS inactive · ') + 'Registered via ' + d.registrar + (d.expires !== '—' ? ' · expires ' + d.expires : ''),
      domBack: () => this.setState({ route: 'domains' }),
      domTabs: tabs,
      domTabDns: s.domTab === 'dns', domTabReg: s.domTab === 'registrar', domTabFwd: s.domTab === 'forwarding', domTabSnd: s.domTab === 'sending',
      // Zone teardown is operator-only and real-data-only (domains.js override).
      zoneShowDns: false, zoneShowFwd: false, zoneShowSend: false,
      zoneDnsLabel: 'Delete DNS zone', zoneFwdLabel: 'Delete email forwarding', zoneSendLabel: 'Delete sending zone',
      zoneDelDns: () => {}, zoneDelFwd: () => {}, zoneDelSend: () => {},
      domShowDelete: false, domDelete: () => {}, domDeleteLabel: 'Delete domain…',
      // Record editor (rows, edit/delete/add) — shared with the real zone, domains.js.
      ...this.dnsEditorVals(s),
      dnsSpin: false, dnsSkelShow: false, dnsSkelRows: [],
      openZoneDlg: () => this.setState({ zoneOpen: true, zoneText: '' }),
      closeZone: () => this.setState({ zoneOpen: false }),
      zoneOpen: s.zoneOpen,
      zoneText: s.zoneText, onZoneText: e => this.setState({ zoneText: e.target.value }),
      hasZoneRecs: zoneRecs.length > 0, zoneEmpty: zoneRecs.length === 0,
      zoneCount: zoneRecs.length + ' record' + (zoneRecs.length === 1 ? '' : 's') + ' parsed' + (zoneSkipText ? ' · ' + zoneSkipText : ''),
      // A zone for another domain parses to nothing; say so instead of the hint.
      zoneEmptyText: zoneSkipText ? 'Nothing to import · ' + zoneSkipText : 'Parsed records will preview here as you paste.',
      zonePreview: zoneRecs.map(r => ({ ...r, bg: this.DNS_TYPE_BG[r.type] || 'var(--panel-2)' })),
      zoneAppend: () => this.setState(st => ({ dnsRecs: [...(st.dnsRecs || []), ...this.parseZone(st.zoneText, d.name).map((r, i) => ({ ...r, uid: Date.now() + i }))], dnsDirty: true, zoneOpen: false, zoneText: '' })),
      zoneReplace: () => this.setState(st => ({ dnsRecs: this.parseZone(st.zoneText, d.name).map((r, i) => ({ ...r, uid: Date.now() + i })), dnsDirty: true, zoneOpen: false, zoneText: '' })),
      openNsvDlg: () => this.setState({ nsvOpen: true, nsvText: (this.state.nsCustom || ['ns11.constellix.com', 'ns21.constellix.com', 'ns31.constellix.com']).join('\n') }),
      closeNsv: () => this.setState({ nsvOpen: false }),
      nsvOpen: s.nsvOpen,
      nsvText: s.nsvText, onNsvText: e => this.setState({ nsvText: e.target.value }),
      saveNsv: () => { const lines = this.state.nsvText.split('\n').map(l => l.trim()).filter(Boolean);
        if (!lines.length) return;
        this.setState({ nsCustom: lines, nsvOpen: false });
        this.runJob('nameservers-update', d.name + ' → ' + lines.length + ' nameservers'); },
      openCtDlg: () => this.setState({ ctOpen: true, ctDraft: { ...ct } }),
      closeCt: () => this.setState({ ctOpen: false }),
      ctOpen: s.ctOpen,
      ctFields: Object.keys(ct).map(label => ({ label, v: (s.ctDraft || {})[label] ?? '',
        on: e => this.setState(st => ({ ctDraft: { ...st.ctDraft, [label]: e.target.value } })) })),
      saveCt: () => { this.setState(st => ({ contact: { ...st.ctDraft }, ctOpen: false }));
        this.runJob('contacts-update', d.name + ' · all 4 roles'); },
      ctLine1: ct.Name + ' · ' + ct.Organization,
      ctLine2: ct.Address + ', ' + ct['City / State'] + ' · ' + ct.Country,
      ctLine3: ct.Email + ' · ' + ct.Phone,
      saveDns: () => { this.runJob('dns-bulk-save', d.name); this.setState({ dnsDirty: false }); },
      discardDns: () => this.setState({ dnsRecs: this.DNS_RECS.map(r => ({ ...r })), dnsDirty: false }),
      importZone: () => this.runJob('dns-import', 'zone file → ' + d.name),
      exportZone: () => this.runJob('dns-export', d.name + ' → BIND'),
      regRegistrar: d.registrar,
      // Design preview shows the connected-registrar variant; the real layer
      // flips these off for externally registered domains.
      regConnected: true, regExternal: false, nsCanEdit: true,
      regCanEdit: false, openDrgDlg: () => {}, drgOpen: false, closeDrg: () => {}, drgLoading: false, drgRows: [],
      togAuto: mkTog('auto', 'Auto-renew'), togLock: mkTog('lock', 'Transfer lock'), togPriv: mkTog('priv', 'WHOIS privacy'),
      authMark: s.copied === 'auth' ? 'Copied ✓' : 'Copy',
      authCopy: () => { try { navigator.clipboard.writeText('XK7-99Q2-RRB1'); } catch (e) {}
        this.setState({ copied: 'auth' }); clearTimeout(this._ct); this._ct = setTimeout(() => this.setState({ copied: '' }), 1400); },
      nsList: (s.nsCustom || ['ns11.constellix.com', 'ns21.constellix.com', 'ns31.constellix.com']).map(n => ({ n })),
      fwdRows, fwdAlias: s.fwdAlias, fwdDest: s.fwdDest,
      onFwdAlias: e => this.setState({ fwdAlias: e.target.value }),
      onFwdDest: e => this.setState({ fwdDest: e.target.value }),
      // Design preview of the inline edit; the real layer PUTs to Mailgun.
      fwdEA: s.fwdEA || '', fwdED: s.fwdED || '', fwdEditLabel: 'Save',
      onFwdEA: e => this.setState({ fwdEA: e.target.value }),
      onFwdED: e => this.setState({ fwdED: e.target.value }),
      fwdEditCancel: () => this.setState({ fwdEdit: '', fwdEA: '', fwdED: '' }),
      fwdEditSave: () => this.setState(st => ({ fwds: st.fwds.map(x => x.uid !== st.fwdEdit ? x
        : { ...x, alias: (st.fwdEA || '').trim().replace(/@.*$/, '') || '*', dest: (st.fwdED || '').trim() }), fwdEdit: '', fwdEA: '', fwdED: '' })),
      addFwd: () => { const a = this.state.fwdAlias.trim(), t = this.state.fwdDest.trim(); if (!a || !t) return;
        this.setState(st => ({ fwds: [...st.fwds, { uid: Date.now(), alias: a.replace(/@.*$/, ''), dest: t, status: 'Pending verification' }], fwdAlias: '', fwdDest: '' }));
        this.runJob('verify-forward', a.replace(/@.*$/, '') + '@' + d.name); },
      mgHost: 'mg.' + d.name,
      mgRecs, mgEvents: this.MG_EVENTS,
      mgSupp: '2 bounces · 0 unsubscribes · 0 complaints',
      // mgLogOpen is not defaulted here: the log dialog is shared with the
      // site page, whose values come first (domains.js mgLogVals).
      mgSuppOpen: false, mgDeployOpen: false, mgRotOpen: false, mgOpenSupp: () => {}, mgOpenRotate: () => {}, mgOpenLog: () => {},
      mgOpenDeploy: () => this.runJob('deploy-mailgun', d.name + ' → SMTP on connected site'),
      dnsNotice: false, dnsNoticeText: '', dnsShowActivate: false, activateZone: () => {},
      fwdActive: true, fwdInactive: false, fwdLoading: false, fwdNotice: false, fwdNoticeText: '', activateFwd: () => {},
      mgActive: true, mgInactive: false, mgLoading: false, mgNotice: false, mgNoticeText: '', mgSetup: () => {},
      mgSetupLabel: 'Set up sending', mgRecsLoading: false,
      regShowAuto: true,
      domHasAccounts: false, domAccounts: [], domCanAssign: false,
      openDmaDlg: () => {}, dmaOpen: false, closeDma: () => {},
      dmaQ: '', onDmaQ: () => {}, dmaRows: [], dmaHasRows: false, dmaEmpty: false,
      ...(this._hydrated ? this.realDomainVals(s, d) : {})
    };
  }

  computeDetail(s) {
    // A site id that is not in the fleet (deleted, or not shared with this
    // user) must NOT fall back to FLEET[0] once hydrated — that wore another
    // site's header over a page whose own loads 404. The template shows the
    // siteMissing panel instead (global vals); the FLEET[0] fallback remains
    // only for the pre-hydration demo shell.
    const site = this.FLEET.find(x => x.id === s.siteId) || (this._hydrated ? null : this.FLEET[0])
      || { id: '', name: '', provider: '', account: '', core: '', visits: '', storage: '', envs: '', updates: 0, vuln: 0, labels: [], plugins: {}, theme: '', backup: '' };
    const real = this._detail && this._detail.siteId === s.siteId ? this._detail : null;
    const isOp = ((window.CC_BOOT && window.CC_BOOT.dcRole) || this.props.role || 'operator') === 'operator';
    // Load the active tab's data whenever the site detail is shown — covers
    // deep links to /account/sites/{id}/{tab}, not just tab clicks. Gated on
    // envs being loaded (stats needs the env's tracker); each loader self-guards
    // against re-fetching, so calling on render is cheap.
    if (real && real.envs && s.route === 'site') setTimeout(() => {
      const tab = this.state.siteTab;
      if (tab === 'stats') this.loadStats('render');
      else if (tab === 'logs') this.loadLogs();
      else if (tab === 'versions') this.loadQuicksaves();
      else if (tab === 'backups') this.loadBackups();
      else if (tab === 'snapshots') this.loadSnapshots();
      else if (tab === 'captures') this.loadCaptures();
      else if (tab === 'timeline') this.loadTimeline();
      else if (tab === 'files') this.loadFiles();
      else if (tab === 'sitedomains') this.loadEnvDomains();
    }, 0);
    const slug = site.name.split('.')[0];
    const host = s.env === 'Staging' ? 'staging-' + site.name : site.name;
    const segBg = l => s.env === l ? 'var(--panel-2)' : 'transparent';
    const segFg = l => s.env === l ? 'var(--ink)' : 'var(--ink-dim)';
    const copyField = (key, value) => {
      try { navigator.clipboard.writeText(String(value == null ? '' : value)); } catch (e) {}
      this.setState({ copied: key }); clearTimeout(this._ct); this._ct = setTimeout(() => this.setState({ copied: '' }), 1400);
    };
    const mkCopy = ([k, v]) => {
      // Passwords render masked; Show/Hide toggles reveal. Clicking anywhere
      // on the row copies the real value (same hit-target as domain rows).
      // Reveal state is keyed per site + env so switching sites never carries
      // a revealed password along.
      const rk = s.siteId + '|' + s.env + '|' + k;
      const isPass = /password/i.test(k);
      const isUrl = /^https?:\/\//i.test(String(v || ''));
      const masked = isPass && !(s.credShow || {})[rk];
      return { k, v: masked ? '••••••••••••••' : v, isPass,
        vTitle: masked ? 'Show password' : 'Hide password',
        revealMark: masked ? 'Show' : 'Hide',
        vToggle: (e) => { if (e && e.stopPropagation) e.stopPropagation();
          if (!isPass) return;
          this.setState(st => ({ credShow: { ...(st.credShow || {}), [rk]: !(st.credShow || {})[rk] } })); },
        mark: s.copied === k ? 'Copied ✓' : 'Copy',
        // URL rows (Site URL, WP admin) open in a new tab on row click; the
        // Copy pill keeps copying via its own handler. Every other row copies
        // on row click, as before.
        isUrl,
        copyTitle: isUrl ? 'Open ' + v + ' in a new tab' : (s.copied === k ? 'Copied' : 'Copy ' + k),
        pillTitle: s.copied === k ? 'Copied' : 'Copy ' + k,
        copy: () => isUrl ? this.safeOpen(v) : copyField(k, v),
        copyPill: (e) => { if (e && e.stopPropagation) e.stopPropagation(); copyField(k, v); } };
    };
    const credRows = (real ? this.realCredPairs(real, s) : [
      ['Site URL', 'https://' + host], ['WP admin', 'https://' + host + '/wp-admin'],
      ['SFTP', slug + '@sftp.kinsta.com:22'], ['SFTP password', 'uY3!kW8#pQ2v'],
      ['Database', 'wp_' + slug.replace(/-/g, '_')], ['DB password', 'mR7$xT4@nL9c'],
      ['SSH', 'ssh ' + slug + '@35.223.94.108']
    ]).map(mkCopy);
    // Tabs are GROUPS of leaves; `siteTab` still stores the LEAF, so every
    // deep link (/sites/135/backups), tab flag and lazy-load keeps working —
    // only the chrome is grouped. A group with one leaf renders no segment row.
    const leaf = this.siteLeaf(s.siteTab);
    const group = this.siteGroupOf(leaf);
    const hostingVals = this.computeHosting ? this.computeHosting(real, s) : { hostShow: false };
    // A plain environment has no plugins, themes or WordPress users to list.
    const plainTabs = this.envIsPlain(real && real.envs ? real.envs.find(e => e.environment === s.env) : null);
    const tabs = this.SITE_TAB_GROUPS.filter(g => (g.id !== 'hosting' || hostingVals.hostShow)
      && !(plainTabs && ['Inventory', 'Users'].includes(g.label))).map(g => ({ label: g.label,
      fg: g.id === group.id ? 'var(--ink)' : 'var(--ink-dim)',
      bg: g.id === group.id ? 'var(--panel-2)' : 'transparent',
      line: g.id === group.id ? 'var(--brand)' : 'transparent', fw: g.id === group.id ? 600 : 500,
      // Entering a group lands on its first leaf, unless the current leaf
      // already belongs to it (clicking the active tab is then a no-op).
      go: () => this.goSiteTab(g.id === group.id ? leaf : g.leaves[0][0]) }));
    const siteSegs = group.leaves.length > 1 ? group.leaves.map(([id, label]) => ({ label,
      fg: leaf === id ? 'var(--ink)' : 'var(--ink-dim)',
      bg: leaf === id ? 'var(--panel-2)' : 'transparent',
      go: () => this.goSiteTab(id) })) : [];
    // The addons list keys off addonKind; when the leaf IS plugins/themes it
    // wins, so a cold deep link to /sites/1/themes renders themes even before
    // goSiteTab has synced the two.
    const sAK = (leaf === 'plugins' || leaf === 'themes') && s.addonKind !== leaf
      ? Object.assign({}, s, { addonKind: leaf }) : s;
    const addonsSrc = real ? this.realAddonSrc(real, sAK) : (sAK.addonKind === 'plugins' ? this.PLUGINS : this.THEMES);
    const excluded = addonsSrc.filter(a => a.excluded);
    const addons = addonsSrc.map(a => { const upd = a.v !== a.latest;
      // Per-env update exclusion (operators; PUT /sites/{id}/settings).
      const doExclude = () => real ? this.toggleAddonExclusion(a, real, sAK)
        : this.toast(a.excluded ? a.slug + ' included in managed updates' : a.slug + ' excluded from managed updates', { kind: 'info' });
      const doToggle = () => real ? this.realToggleAddon(a, real, s) : this.runJob(a.active ? 'deactivate' : 'activate', a.slug + ' on ' + site.name);
      const doUpdate = () => real
        ? this.aaRunCode((sAK.addonKind === 'themes' ? 'wp theme update ' : 'wp plugin update ') + a.slug + ' --skip-themes --skip-plugins', a.slug + ' on ' + site.name)
        : this.runJob('update', a.slug + ' ' + a.v + ' → ' + a.latest + ' on ' + site.name);
      const doDelete = () => real ? this.realDeleteAddon(a, real, sAK)
        : this.runJob((sAK.addonKind === 'plugins' ? 'plugin' : 'theme') + ' delete', a.slug + ' on ' + site.name);
      return { ...a, upd,
      isMu: !!a.mu, notMu: !a.mu,
      exclB: !!a.excluded,
      vulnB: !!(site.vuln && a.slug === 'gravityforms'),
      dot: a.mu ? 'var(--ink-dim)' : a.active ? 'var(--ok)' : 'var(--rule)',
      statusLabel: a.mu ? a.muLabel : a.active ? 'Active' : 'Inactive',
      toggleLabel: a.active ? 'Deactivate' : 'Activate',
      doToggle, doUpdate,
      ctx: (e) => this.openCtxMenu(e, a.mu ? [
        { label: 'Copy slug', act: () => this.ctxCopy(a.slug, 'slug') }
      ] : [
        ...(upd ? [{ label: 'Update to ' + a.latest, act: doUpdate }] : []),
        { label: a.active ? 'Deactivate' : 'Activate', act: doToggle },
        ...(isOp ? [{ label: a.excluded ? 'Include in managed updates' : 'Exclude from managed updates', act: doExclude }] : []),
        { label: 'Copy slug', act: () => this.ctxCopy(a.slug, 'slug') },
        { label: 'Delete…', danger: true, act: doDelete }
      ]) }; });
    // Real: pending updates across BOTH kinds via the fleet update-queue
    // targets (uqUpdateTarget never offers a downgrade; mu/dropins excluded).
    const updCount = real
      ? ['plugins', 'themes'].reduce((n, k) => n + this.realAddonSrc(real, Object.assign({}, sAK, { addonKind: k }))
          .filter(a => !a.mu && a.latest !== a.v).length, 0)
      : this.PLUGINS.concat(this.THEMES).filter(a => a.v !== a.latest).length;
    const qsFiles = real ? this.realQsFiles(real, s) : this.QS_FILES;
    const curPath = qsFiles.some(f => f.path === s.qsFile) ? s.qsFile : (qsFiles[0] ? qsFiles[0].path : '');
    const curFile = qsFiles.find(f => f.path === curPath) || { path: '', st: 'M', add: 0, del: 0, diff: [] };
    if (!curFile.diff) curFile.diff = [['ctx', 'Loading diff…']];
    const mkLine = ([kind, text]) => ({ text,
      fg: kind === 'add' ? 'var(--ok)' : kind === 'del' ? 'var(--bad)' : 'var(--ink-dim)',
      bg: kind === 'add' ? 'var(--ok-soft)' : kind === 'del' ? 'var(--bad-soft)' : 'transparent' });
    const splitRows = curFile.diff.map(([kind, text]) => kind === 'del'
      ? { l: text, r: '', lbg: 'var(--bad-soft)', rbg: 'transparent', lfg: 'var(--bad)', rfg: 'var(--ink-dim)' }
      : kind === 'add' ? { l: '', r: text, lbg: 'transparent', rbg: 'var(--ok-soft)', lfg: 'var(--ink-dim)', rfg: 'var(--ok)' }
      : { l: text, r: text, lbg: 'transparent', rbg: 'transparent', lfg: 'var(--ink-dim)', rfg: 'var(--ink-dim)' });
    const qsSrc = real ? this.realQuicksaves(real) : this.QUICKSAVES;
    const quicksaves = qsSrc.map(qk => ({ ...qk,
      hash: qk.hashShort || qk.hash,
      kindBg: qk.kind === 'Update' ? 'var(--warn-soft)' : qk.kind === 'Manual' ? 'var(--brand-soft)' : 'var(--panel-2)',
      openD: () => { this.setState({ qsDialog: qk.hash, qsView: 'components', qsFile: '' }); if (real && qk.hash) this.loadQuicksaveDetail(qk.hash); },
      doRollback: () => real ? this.realRollbackAll(real, qk.hash) : this.runJob('rollback', site.name + ' → ' + qk.hash) }));
    // Guard on a non-empty selection: the loading-placeholder rows carry
    // hash/id '' which would match the initial '' state and ghost the dialog.
    const dlgQk = s.qsDialog ? qsSrc.find(q => q.hash === s.qsDialog) : null;
    const stMap = { A: ['var(--ok-soft)', 'var(--ok)'], M: ['var(--warn-soft)', 'var(--ink)'], D: ['var(--bad-soft)', 'var(--bad)'] };
    const dlgFiles = qsFiles.map(f => { const stC = stMap[f.st] || ['var(--panel-2)', 'var(--ink-dim)'];
      return { ...f, addN: f.add === '' ? '' : '+' + f.add, delN: f.del === '' ? '' : '−' + f.del,
      stBg: stC[0], stFg: stC[1],
      pick: () => { this.setState({ qsFile: f.path, qsView: 'diff' }); if (real) this.loadQsDiff(s.qsDialog, f.path); } }; });
    const mkComp = c => ({ ...c,
      rowBg: c.deleted ? 'var(--bad-soft)' : c.added ? 'var(--ok-soft)' : 'transparent',
      deco: c.deleted ? 'line-through' : 'none',
      nameFg: c.deleted ? 'var(--bad)' : 'var(--ink)',
      verCell: c.deleted ? c.from : c.added ? c.to : c.updated ? ((c.from && c.from !== c.to) ? c.from + ' → ' + c.to : c.to) : (c.from || c.to || '—'),
      verFg: c.updated ? 'var(--ink)' : 'var(--ink-dim)',
      badge: c.added ? 'New' : c.deleted ? 'Deleted' : c.updated ? 'Updated' : '',
      badgeBg: c.added ? 'var(--ok-soft)' : c.deleted ? 'var(--bad-soft)' : 'var(--warn-soft)',
      hasBadge: !!(c.added || c.deleted || c.updated),
      canView: !!c.viewFile,
      viewChanges: () => this.setState({ qsFile: c.viewFile, qsView: 'diff' }),
      rollback: () => this.setState({ rbComp: c.name }) });
    const dlgIdx = s.qsDialog ? qsSrc.findIndex(q => q.hash === s.qsDialog) : -1;
    const prevQk = dlgIdx >= 0 ? qsSrc[dlgIdx + 1] : null;
    const bkSrc = real ? (real.backups === null ? [{ id: '', idShort: '', when: 'Loading backups…', size: '', files: '' }] : (real.backups || [])) : this.BACKUPS;
    const backups = bkSrc.map(b => ({ ...b,
      id: b.idShort || b.id,
      openB: () => { this.setState({ bkDialog: b.id, bkSel: {}, bkPreview: '' }); if (real && b.id) this.loadBackupTree(b.id); },
      doSnapshot: () => real ? this.realBackupSnapshot(real, { ...s, bkDialog: b.id }) : this.runJob('snapshot', b.id + ' on ' + site.name) }));
    const bkDlg = s.bkDialog ? bkSrc.find(b => b.id === s.bkDialog) : null;
    const bkTreeSrc = real ? this.realBkTree(real, s) : this.BK_TREE;
    const flatAll = [];
    const flattenAll = nodes => nodes.forEach(n => { flatAll.push(n); if (n.children) flattenAll(n.children); });
    flattenAll(bkTreeSrc);
    const bkRows = [];
    const walk = (nodes, depth) => nodes.forEach(n => {
      const open = !!s.bkDirs[n.p];
      bkRows.push({ key: n.p,
        name: n.dir ? n.p.replace(/\/$/, '').split('/').pop() + '/' : n.p.split('/').pop(),
        meta: n.meta,
        pad: (14 + depth * 20) + 'px',
        arrow: n.dir && !n.omitted ? (open ? '▾' : '▸') : '',
        fg: n.omitted ? 'var(--ink-dim)' : 'var(--ink)',
        check: s.bkSel[n.p] ? '✓' : '', checkBg: s.bkSel[n.p] ? 'var(--brand)' : 'var(--paper)',
        toggleSel: (e) => { e.stopPropagation(); if (n.omitted) return;
          const val = !this.state.bkSel[n.p];
          const upd = { [n.p]: val };
          if (n.dir) flatAll.filter(x => x.p !== n.p && x.p.startsWith(n.p)).forEach(x => { upd[x.p] = val; });
          this.setState(st => ({ bkSel: { ...st.bkSel, ...upd } })); },
        rowClick: () => { if (n.dir && !n.omitted) this.setState(st => ({ bkDirs: { ...st.bkDirs, [n.p]: !st.bkDirs[n.p] } }));
          else if (n.prev) { this.setState({ bkPreview: n.p }); if (real) this.loadBackupPreview(n.p); } } });
      if (n.dir && open && n.children) walk(n.children, depth + 1);
    });
    walk(bkTreeSrc, 0);
    const selKeys = Object.keys(s.bkSel).filter(k => s.bkSel[k]);
    const topSel = selKeys.filter(k => !selKeys.some(o => o !== k && o.endsWith('/') && k.startsWith(o)));
    let selCnt = 0, selKb = 0;
    topSel.forEach(p => { const n = flatAll.find(x => x.p === p); if (n) { selCnt += n.cnt || 1; selKb += n.kb || 0; } });
    const fmtKb = kb => kb < 1024 ? Math.round(kb) + ' kB' : kb < 1048576 ? (kb / 1024).toFixed(1) + ' MB' : (kb / 1048576).toFixed(1) + ' GB';
    const dUsersBase = real ? this.realUserRows(real, s) : this.WP_USERS.map(u => ({ ...u, e: u.e.replace('SITE', site.name),
      init: u.n.split(' ').map(w => w[0]).join('').slice(0, 2).toUpperCase(),
      magic: () => this.runJob('magiclogin', u.e.replace('SITE', site.name)) }));
    // Row menu built FROM the row's own actions (rule: menus can never drift).
    const dUsers = dUsersBase.map(u => { const openDel = () => this.setState({ dsuOpen: true, dsu: { username: u.n, reassign: null } });
      return { ...u, del: openDel, ctx: (e) => this.openCtxMenu(e, [
        { label: 'Magic login', act: u.magic },
        { label: 'Copy email', act: () => this.ctxCopy(u.e, 'email') },
        { label: 'Delete user…', act: openDel }
      ]) }; });
    // New-user + delete-user dialog state (v1 parity: delete requires reassign)
    const nsu = s.nsu || {};
    const nsuRole = nsu.role || 'subscriber';
    const nsuRoles = ['administrator', 'editor', 'author', 'contributor', 'subscriber'].map(r => ({ label: r,
      bd: nsuRole === r ? 'var(--brand)' : 'var(--rule)',
      bg: nsuRole === r ? 'var(--brand-soft)' : 'var(--paper)',
      fg: nsuRole === r ? 'var(--brand-ink)' : 'var(--ink-dim)',
      go: () => this.setState(st => ({ nsu: { ...st.nsu, role: r } })) }));
    const dsu = s.dsu || {};
    const dsuUsers = dUsersBase.filter(u => u.n !== dsu.username).map(u => ({ label: u.n, sub: u.e,
      mark: dsu.reassign === u.ID ? '✓' : '',
      bg: dsu.reassign === u.ID ? 'var(--brand-soft)' : 'transparent',
      pick: () => this.setState(st => ({ dsu: { ...st.dsu, reassign: u.ID, reassignLogin: u.n } })) }));
    const logChips = (real ? this.realLogFiles(real, s) : ['error.log', 'access.log', 'debug.log']).map(f => ({ label: f.split('/').pop(),
      bg: s.logFile === f ? 'var(--brand-soft)' : 'transparent',
      fg: s.logFile === f ? 'var(--brand-ink)' : 'var(--ink-dim)',
      bd: s.logFile === f ? 'var(--brand)' : 'transparent',
      go: () => real ? this.pickLogFile(f) : this.setState({ logFile: f }) }));
    const logLines = (real ? this.realLogLines(real, s) : (this.LOGS[s.logFile] || []).map(text => ({ text })))
      .map((l, i) => ({ ...l, segs: this.logSegments(l.text || ''), n: l.ph ? '' : String(i + 1) }));
    // A plain site on our own servers (HTML files, no WordPress): no WordPress
    // login, no sync-data (it reads WordPress over SSH), no WP version.
    const curEnv = real && real.envs ? real.envs.find(e => e.environment === s.env) : null;
    const isPlain = this.envIsPlain(curEnv);
    return {
      dName: site.name,
      dIsWp: !isPlain,
      // On a plain environment the quick pushes (provider pushes of WordPress)
      // go; the card stays for operators, whose Deploy between environments
      // still works for the site's other environments.
      dDeployCardShow: !isPlain || (this.envIsOp() && !!(real && real.envs && real.envs.length > 1)),
      // Split so the account name can be its own clickable segment. Design-mode
      // fixtures carry an account name but no id, so the link only renders when
      // there is somewhere to go; otherwise the name stays plain text.
      // The environment pill carries the host and the health cards the
      // versions, visits and storage, so the line under the name is the account.
      dMetaPre: '',
      dAcct: site.account,
      dAcctIsLink: !!( site.account && site.accountId ),
      dAcctPlain: !( site.account && site.accountId ),
      dAcctGo: () => this.openAccount(site.accountId),
      // The selected environment's own facts (another environment can run
      // another WordPress, at another host); the site's when it has none.
      dMetaPost: isPlain ? 'Plain site' : '', dHasMetaPost: isPlain,
      pBg: segBg('Production'), pFg: segFg('Production'), sBg: segBg('Staging'), sFg: segFg('Staging'),
      hasStaging: real && real.envs ? real.envs.some(e => e.environment === 'Staging') : true,
      noStaging: !!(real && real.envs) && !real.envs.some(e => e.environment === 'Staging'),
      // Swap rides Kinsta's pre-push backup of production, so it needs a
      // Kinsta-linked site with both environments.
      canSwap: real && real.envs ? (real.site || {}).provider === 'kinsta' && !!(real.site || {}).provider_site_id
        && real.envs.some(e => e.environment === 'Staging' && (e.host || 'kinsta') === 'kinsta')
        && real.envs.some(e => e.environment === 'Production' && (e.host || 'kinsta') === 'kinsta') : true,
      setEnvProd: () => this.setEnv('Production'), setEnvStag: () => this.setEnv('Staging'),
      // One tab per environment, as the Manager orders them (Production,
      // Staging, then the rest); Production alone until the site loads.
      envTabs: (real && real.envs ? real.envs.map(e => e.environment) : ['Production']).map(name => ({
        label: name, bg: segBg(name), fg: segFg(name), pick: () => this.setEnv(name)
      })),
      backToSites: () => this.setState({ route: 'sites' }),
      dSync: () => real ? this.realSync(real, s) : this.runJob('sync-data', site.name),
      dTerm: () => this.setState({ dockOpen: true }),
      dWpLogin: () => real ? this.realMagicLogin(real, s) : this.runJob('magiclogin', site.name),
      // Deploys are destructive (they overwrite the target environment) — the
      // buttons open the confirm dialog; depGo runs the actual push. Three
      // directions: 'up' (staging → production), 'down' (production → staging),
      // 'other' (current env → an env on another site, picked in the pto dialog),
      // plus 'swap' (staging and production trade places).
      pushEnv: () => this.setState({ deployConfirm: 'up' }),
      pullEnv: () => this.setState({ deployConfirm: 'down' }),
      swapEnv: () => this.setState({ deployConfirm: 'swap' }),
      ...this.computeDeployConfirm(real, s, site),
      ...this.computePushToOther(real, s, site),
      dTabs: tabs,
      ...(this.siteHeadVals ? this.siteHeadVals(real, s, site, curEnv) : {}),
      dSegs: siteSegs, dSegsShow: siteSegs.length > 0,
      // Flags key off the normalized LEAF, so a legacy 'addons' link still
      // renders the plugins list.
      tabOverview: leaf === 'overview', tabStats: leaf === 'stats',
      tabAddons: leaf === 'plugins' || leaf === 'themes', tabVersions: leaf === 'versions',
      tabBackups: leaf === 'backups', tabSnapshots: leaf === 'snapshots', tabCaptures: leaf === 'captures',
      tabUsers: leaf === 'users', tabLogs: leaf === 'logs', tabTimeline: leaf === 'timeline',
      tabRegistry: leaf === 'registry', tabScheduled: leaf === 'scheduled',
      tabFiles: leaf === 'files',
      tabSiteDomains: leaf === 'sitedomains',
      tabHosting: leaf === 'hosting' && !!hostingVals.hostShow,
      ...hostingVals,
      ...(this.computeApm ? this.computeApm(real, s, hostingVals) : { tabApm: false }),
      ...(this.computeNetwork ? this.computeNetwork(real, s) : { netShow: false, netTenantShow: false, netRows: [], netFilterShow: false }),
      ...this.envDomainsVals(real, s),
      credRows,
      ...this.sftpCopyVals(real, s),
      ...(this.coveLocalVals ? this.coveLocalVals(real, s) : { coveShow: false, coveOpen: false }),
      // The Overview's health cards (hCards) come from siteHeadVals (site-overview.js).
      openStats: () => this.goSiteTab('stats'),
      statG: s.statG, statR: s.statR,
      ddStatGOpen: s.ddOpen === 'statG',
      ddToggleStatG: () => this.setState(st => ({ ddOpen: st.ddOpen === 'statG' ? '' : 'statG', ddQ: '' })),
      ddStatGOpts: this.ddOpts(real ? ['Daily', 'Monthly', 'Yearly'] : ['Daily', 'Weekly', 'Monthly'], s.statG, 'statG')
        .map(o => real ? { ...o, pick: () => { o.pick(); setTimeout(() => this.loadStats(), 0); } } : o),
      ddStatROpen: s.ddOpen === 'statR',
      ddToggleStatR: () => this.setState(st => ({ ddOpen: st.ddOpen === 'statR' ? '' : 'statR', ddQ: '' })),
      ddStatROpts: this.ddOpts(['Last 7 days', 'Last 28 days', 'Last 90 days', 'This year'], s.statR, 'statR')
        .map(o => real ? { ...o, pick: () => { o.pick(); setTimeout(() => this.loadStats(), 0); } } : o),
      shareChips: ['Off', 'Private', 'Public'].map(label => ({ label,
        bg: s.statShare === label ? 'var(--brand-soft)' : 'var(--paper)',
        fg: s.statShare === label ? 'var(--brand-ink)' : 'var(--ink-dim)',
        bd: s.statShare === label ? 'var(--brand)' : 'var(--rule)',
        go: () => this.setState({ statShare: label }) })),
      statPrivate: s.statShare === 'Private', statShared: s.statShare !== 'Off',
      statPw: s.statPw, onStatPw: e => this.setState({ statPw: e.target.value }),
      statLinkMark: s.copied === 'statlink' ? 'Copied ✓' : 'Copy share link',
      copyStatLink: () => { try { navigator.clipboard.writeText('https://' + site.name + '/stats?share=…'); } catch (e) {}
        this.setState({ copied: 'statlink' }); clearTimeout(this._ct); this._ct = setTimeout(() => this.setState({ copied: '' }), 1400); },
      statTilesBig: [
        { k: 'Visitors', v: '9,120', delta: '+6%', deltaFg: 'var(--ok)' },
        { k: 'Pageviews', v: '24,388', delta: '+8%', deltaFg: 'var(--ok)' },
        { k: 'Avg time on site', v: '1m 42s', delta: '', deltaFg: 'var(--ink-dim)' },
        { k: 'Bounce rate', v: '38%', delta: '−3%', deltaFg: 'var(--ok)' }
      ],
      statChartLabel: s.statG.toLowerCase() + ' · ' + s.statR.toLowerCase() + ' · Fathom',
      statBars: (() => { const n = s.statG === 'Daily' ? 28 : s.statG === 'Weekly' ? 12 : 6;
        return Array.from({ length: n }, (_, i) => { const h = 28 + ((i * 37 + 11) % 58);
          return { h, tip: Math.round(h * 14) + ' views', date: 'Day ' + (i + 1), views: String(Math.round(h * 14)), visits: String(Math.round(h * 9)), enter: () => this.setState({ chartHoverIdx: i }), bg: i === n - 1 ? 'var(--brand)' : 'color-mix(in srgb, var(--brand) 38%, transparent)' }; }); })(),
      statsShowPerf: true, chartMove: e => { const r = e.currentTarget.getBoundingClientRect(); this.setState({ chartHoverX: Math.round(e.clientX - r.left), chartHoverY: Math.round(e.clientY - r.top) }); }, chartLeave: () => this.setState({ chartHoverIdx: -1 }),
      chartTipShow: false, chartTipLeft: 0, chartTipTop: 0, chartTipDate: '', chartTipViews: '', chartTipVisits: '',
      topPages: [['/', '4,812'], ['/shop/', '2,391'], ['/about/', '1,204'], ['/blog/summer-arrangements/', '986'], ['/contact/', '743']].map(([k, v]) => ({ k, v })),
      topRefs: [['direct', '4,201'], ['google.com', '3,104'], ['instagram.com', '1,822'], ['facebook.com', '640'], ['pinterest.com', '512']].map(([k, v]) => ({ k, v })),
      perfRows: [['TTFB (p75)', '142 ms'], ['Largest Contentful Paint (p75)', '1.8 s'], ['Checks · last 24h', '288 · all passing']].map(([k, v]) => ({ k, v })),
      ...(real ? this.realStatVals(s, site) : (window.CC_BOOT ? this.emptyStatVals() : { statsNotice: false, statsNoticeText: '', statTokenCardShow: false })),
      // Performance monitor (performance.js) — guarded, later mixin.
      ...(this.computePerf ? this.computePerf(s) : { pmCardShow: false, pmOpen: false }),
      // Site removal — request (any role) vs hard delete (operators only).
      ...(this.computeRemoval ? this.computeRemoval(s, real ? site : null, isOp) : { rmMarked: false, rmCanDelete: false, rmRequestShow: false, delOpen: false, rmOpen: false, closeRm: () => {}, rmGo: () => {}, rmEnvs: [], rmEnvCount: '' }),
      usShow: !!real && (window.CC_BOOT || {}).dcRole === 'operator' && !isPlain,
      ...(this.computeUptimeMonitor ? this.computeUptimeMonitor(real, s, isOp) : { umShow: false }),
      openUpdSettings: () => this.openUpdSettings(real, s),
      ...this.updSettingsVals(real, s),
      // Uptime monitor and Managed updates are operator-only rows: operators
      // get the monitor as a switch row (umShow) plus the Managed updates
      // value and its Update settings link; everyone else sees neither.
      envRows: (real ? this.realEnvRows(real, s) : [['WordPress', site.core], ['PHP', '8.3.8'], ['Storage', site.storage], ['Visits / yr', site.visits], ['Uptime monitor', 'On · 99.98%'], ['Managed updates', site.updates ? site.updates + ' pending' : 'Up to date']])
        // WordPress, PHP, storage and visits are on the health cards now.
        .filter(([k]) => !['Uptime monitor', 'WordPress', 'PHP', 'Storage', 'Visits / yr'].includes(k) && (k === 'Managed updates' ? isOp && !isPlain : true)).map(([k, v]) => ({
        k, v,
        copyTitle: s.copied === 'env:' + k ? 'Copied' : 'Copy ' + k,
        copy: () => copyField('env:' + k, v)
      })),
      // PHP version, Clear cache and Redirects (site-settings.js) head the card
      // for everyone on our servers or Kinsta; otherwise customers only see it
      // when the site has subsites.
      ...(this.siteSettingsVals ? this.siteSettingsVals(real, s) : { ssetShow: false }),
      envCardShow: !!isOp || !!(this.siteSettingsHost && this.siteSettingsHost(real, s)) || (real ? this.realEnvRows(real, s) : []).some(([k]) => k === 'Subsites'),
      ...(this.connectVals ? this.connectVals(credRows, s, real) : {}),
      ...this.overviewDomainVals((real && real.domains
        ? real.domains.map(d => ({ name: (d && d.name) || String(d), did: d && d.domain_id ? String(d.domain_id) : '' }))
        : [site.name, 'www.' + site.name].map(name => ({ name, did: '' })))
        .map(d => ({ ...d, open: () => { if (d.did) this.openDomain(d.did); } })), s),
      dGoDomains: () => this.setState({ route: 'domains' }),
      sharedRows: (real && real.sharedWith
        ? [...real.sharedWith.map(a => ({ uid: 'acc' + a.account_id, name: this.decodeHtml(a.name), accId: String(a.account_id),
            isCust: !!(real.site && String(real.site.customer_id) === String(a.account_id)),
            isBill: !!(real.site && String(real.site.account_id) === String(a.account_id)) })),
           // Pending invites sent this session, only on the site they were sent from.
           ...(s.shared || []).filter(sh => sh.siteId === real.siteId)]
        : (s.shared || this.SHARED_INIT)).map(sh => ({ ...sh,
        // Real rows wear their role chips (a row can be both contacts); sample
        // and pending-invite rows keep the old single level chip.
        chips: sh.isCust || sh.isBill
          ? [...(sh.isCust ? [{ t: 'Customer', bg: 'var(--brand-soft)', fg: 'var(--brand-ink)' }] : []),
             ...(sh.isBill ? [{ t: 'Billing', bg: 'var(--ok-soft)', fg: 'var(--ok)' }] : [])]
          : [{ t: sh.level || (sh.pending ? 'Invited' : 'Shared'),
               bg: sh.owner ? 'var(--brand-soft)' : 'var(--panel-2)',
               fg: sh.owner ? 'var(--brand-ink)' : 'var(--ink-dim)' }],
        sub: sh.pending ? 'invite sent — pending' : (sh.people !== undefined ? sh.people + (sh.people === 1 ? ' person' : ' people') : 'account with access'),
        removable: !sh.owner && !!sh.pending,
        hasMenu: !!(isOp && real && sh.accId),
        // Contact reassignment + unassign live in the row menu (right-click or
        // the ⋯ button). The customer/billing account can't be removed —
        // reassign the role first (v1's mandatory-toggle invariant).
        ctx: (e) => {
          if (!(isOp && real && sh.accId)) return;
          this.openCtxMenu(e, [
            ...(!sh.isCust ? [{ label: 'Set as customer contact', act: () => this.saveSiteAccounts({ customer_id: sh.accId }, sh.name + ' is now the customer contact') }] : []),
            ...(!sh.isBill ? [{ label: 'Set as billing contact', act: () => this.saveSiteAccounts({ account_id: sh.accId }, sh.name + ' is now the billing contact') }] : []),
            { label: 'Open account', act: () => this.openAccount(sh.accId) },
            ...(!sh.isCust && !sh.isBill ? [{ label: 'Remove from site', act: async () => {
              if (await this.uiConfirm('Remove ' + sh.name + ' from this site?')) this.saveSiteAccounts({ shared_with: this.siteAcctIds(real).filter(id => id !== sh.accId) }, 'Removed ' + sh.name); } }] : [])
          ]);
        },
        open: () => { if (sh.accId) this.openAccount(sh.accId); },
        remove: () => this.setState(st => ({ shared: (st.shared || []).filter(x => x.uid !== sh.uid) })) })),
      ...(this.computeAssignAccount ? this.computeAssignAccount(real, s) : {}),
      shareDraft: s.shareDraft, onShareDraft: e => this.setState({ shareDraft: e.target.value }),
      doShare: () => { if (real) { this.openShareDialog(); return; }
        if (window.CC_BOOT) { this.toast('Site details still loading…', { kind: 'info' }); return; }
        const v = this.state.shareDraft.trim(); if (!v) return;
        this.setState(st => ({ shared: [...(st.shared || this.SHARED_INIT), { uid: Date.now(), name: v, people: 0, level: 'Sites only', pending: true }], shareDraft: '' }));
        this.runJob('grant-access', v + ' → ' + site.name); },
      ...this.computeShareDialog(real, s, site),
      ...(this.kinstaAccessVals ? this.kinstaAccessVals(real, s) : { kaShow: false, kaOpen: false }),
      // Not for an environment on our servers (a Kinsta site's Development, say): no phpMyAdmin there.
      showPma: (!!(real && real.site && ['kinsta', 'rocketdotnet'].includes(real.site.provider)) && !(this.siteSettingsHost && this.siteSettingsHost(real, s) === 'captaincore')) || (!real && !window.CC_BOOT),
      openPma: () => { if (real) this.realPhpMyAdmin(real, s); },
      akpBg: s.addonKind === 'plugins' ? 'var(--panel-2)' : 'transparent', akpFg: s.addonKind === 'plugins' ? 'var(--ink)' : 'var(--ink-dim)',
      aktBg: s.addonKind === 'themes' ? 'var(--panel-2)' : 'transparent', aktFg: s.addonKind === 'themes' ? 'var(--ink)' : 'var(--ink-dim)',
      setAddP: () => this.setState({ addonKind: 'plugins' }), setAddT: () => this.setState({ addonKind: 'themes' }),
      // The managed-update button is always offered (v1's "Manual update"):
      // it wears the pending count when the fleet update queue knows of any,
      // and a neutral "Run managed update" otherwise. tools.js owns the run.
      addons, hasUpdates: updCount > 0,
      updateAllLabel: updCount > 0 ? 'Update all (' + updCount + ')' : 'Run managed update',
      uaBd: updCount > 0 ? 'var(--warn)' : 'var(--rule)', uaBg: updCount > 0 ? 'var(--warn-soft)' : 'var(--paper)',
      uaTitle: updCount > 0 ? 'Managed update: quicksave, update the ' + updCount + ' pending, quicksave again'
        : 'Managed update: quicksave, update whatever is pending on the site, quicksave again',
      exclCount: excluded.length ? excluded.length + ' excluded from updates' : '',
      doUpdateAll: () => {
        if (!real) { this.runJob('update-wp', site.name + ' · ' + updCount + ' components'); return; }
        this.toolManagedUpdate(real, s);
      },
      ...this.computeAddAddon(real, s, site),
      ...this.computeFiles(real, s),
      quicksaves, newQuicksave: () => real ? this.realNewQuicksave(real) : this.runJob('quicksave', site.name),
      qsDialogOpen: !!dlgQk,
      dlgHash: dlgQk ? (dlgQk.hashShort || dlgQk.hash) : '', dlgDesc: dlgQk ? dlgQk.desc : '', dlgWhen: dlgQk ? dlgQk.when : '',
      dlgSummary: dlgQk ? dlgQk.summary : '',
      dlgMoreFiles: !real && dlgQk && dlgQk.more > 0 ? '… ' + dlgQk.more + ' more files — search or narrow by component to see the rest.' : '',
      closeQsDlg: () => this.setState({ qsDialog: '' }),
      dlgIsComp: s.qsView === 'components', dlgIsFiles: s.qsView === 'files', dlgIsDiff: s.qsView === 'diff',
      dlgNotDiff: s.qsView !== 'diff',
      dlgCompFg: s.qsView === 'components' ? 'var(--ink)' : 'var(--ink-dim)',
      dlgCompBg: s.qsView === 'components' ? 'var(--panel-2)' : 'transparent',
      dlgFilesFg: s.qsView === 'files' ? 'var(--ink)' : 'var(--ink-dim)',
      dlgFilesBg: s.qsView === 'files' ? 'var(--panel-2)' : 'transparent',
      setDlgComp: () => this.setState({ qsView: 'components' }),
      setDlgFiles: () => this.setState({ qsView: 'files' }),
      dlgThemes: (real ? this.realQsComponents(real, s, 'theme') : this.QS_COMPONENTS.filter(c => c.kind === 'theme')).map(mkComp),
      dlgPlugins: (real ? this.realQsComponents(real, s, 'plugin') : this.QS_COMPONENTS.filter(c => c.kind === 'plugin')).map(mkComp),
      dlgFiles, dlgFilePath: curPath,
      dlgDiff: curFile.diff.map(mkLine), dlgSplit: splitRows,
      backToFiles: () => this.setState({ qsView: 'files' }),
      dlgSandbox: () => real ? this.realSandbox(real, s.qsDialog) : this.runJob('sandbox', 'Playground preview of ' + (dlgQk ? dlgQk.hash : '')),
      dlgRollback: () => real ? this.realRollbackAll(real, s.qsDialog) : this.runJob('rollback', site.name + ' → ' + (dlgQk ? dlgQk.hash : '')),
      dlgRestoreFile: () => real ? this.realRestoreFile(real, s.qsDialog, curPath) : this.runJob('restore-file', curPath.split('/').pop() + ' from ' + (dlgQk ? dlgQk.hash : '')),
      rbOpen: !!s.rbComp,
      rbTitle: 'Roll back ' + s.rbComp + '?',
      rbThisSub: dlgQk ? dlgQk.when + ' · ' + dlgQk.hash : '',
      rbPrevSub: prevQk ? prevQk.when + ' · ' + prevQk.hash : 'No earlier quicksave',
      closeRb: () => this.setState({ rbComp: '' }),
      rbPickThis: () => { if (real) { const c = this.realQsComponents(real, s, 'theme').concat(this.realQsComponents(real, s, 'plugin')).find(x => x.name === s.rbComp);
          if (c) this.realRollbackComponent(real, s.qsDialog, c, 'this'); }
        else this.runJob('rollback-component', s.rbComp + ' → version in ' + (dlgQk ? dlgQk.hash : ''));
        this.setState({ rbComp: '' }); },
      rbPickPrev: () => { if (!prevQk) return;
        if (real) { const c = this.realQsComponents(real, s, 'theme').concat(this.realQsComponents(real, s, 'plugin')).find(x => x.name === s.rbComp);
          if (c) this.realRollbackComponent(real, s.qsDialog, c, 'previous'); }
        else this.runJob('rollback-component', s.rbComp + ' → version in ' + prevQk.hash);
        this.setState({ rbComp: '' }); },
      qsUnified: s.diffMode === 'unified', qsSplit: s.diffMode === 'split',
      uniBg: s.diffMode === 'unified' ? 'var(--panel-2)' : 'transparent', uniFg: s.diffMode === 'unified' ? 'var(--ink)' : 'var(--ink-dim)',
      splBg: s.diffMode === 'split' ? 'var(--panel-2)' : 'transparent', splFg: s.diffMode === 'split' ? 'var(--ink)' : 'var(--ink-dim)',
      setUni: () => this.setState({ diffMode: 'unified' }), setSplit: () => this.setState({ diffMode: 'split' }),
      backups, backupNow: () => real ? this.realBackupNow(real) : this.runJob('backup', site.name),
      bkRows,
      bkDlgOpen: !!bkDlg, bkDlgId: bkDlg ? (bkDlg.idShort || bkDlg.id) : '', bkDlgWhen: bkDlg ? bkDlg.when : '',
      bkDlgMeta: bkDlg ? bkDlg.size + ' · ' + bkDlg.files : '',
      closeBkDlg: () => this.setState({ bkDialog: '', bkPreview: '', bkSel: {} }),
      bkDlgSnapshot: () => real ? this.realBackupSnapshot(real, s) : this.runJob('snapshot', (bkDlg ? bkDlg.id : '') + ' on ' + site.name),
      bkHasSel: selCnt > 0,
      bkSelTitle: selCnt.toLocaleString() + ' items selected',
      bkSelSize: fmtKb(selKb),
      bkDownload: () => { if (real) { this.realBackupDownload(real, s, topSel, flatAll); return; }
        this.runJob('backup-download-notify', selCnt.toLocaleString() + ' items (' + fmtKb(selKb) + ') → austin@anchor.host'); this.setState({ bkSel: {} }); },
      cancelSel: () => this.setState({ bkSel: {} }),
      bkShowPrev: !!s.bkPreview && selCnt === 0,
      bkShowPlaceholder: selCnt === 0 && !s.bkPreview,
      selectAll: () => { const upd = {}; flatAll.forEach(n => { if (!n.omitted) upd[n.p] = true; }); this.setState({ bkSel: upd }); },
      bkPrevPath: s.bkPreview,
      bkPrevLines: real ? this.realBkPreviewLines(real, s) : (this.PREVIEWS[s.bkPreview] || this.PREVIEWS.default || []).map(text => ({ text })),
      closePrev: () => this.setState({ bkPreview: '' }),
      snapFilter: s.snapFilter,
      ddSnapOpen: s.ddOpen === 'snap',
      ddToggleSnap: () => this.setState(st => ({ ddOpen: st.ddOpen === 'snap' ? '' : 'snap', ddQ: '' })),
      ddSnapOpts: this.ddOpts(['Everything', 'Database', 'Themes', 'Plugins', 'Uploads'], s.snapFilter, 'snapFilter'),
      createSnap: () => real ? this.realCreateSnapshot(real, s) : this.runJob('snapshot', this.state.snapFilter + ' · ' + site.name),
      snapshots: (real ? this.realSnapshots(real) : this.SNAPSHOTS).map(sn => { const expired = sn.expires === 'expired'; return { ...sn, expired, live: !expired,
        expLabel: expired ? 'Link expired' : 'Link expires in ' + sn.expires,
        expFg: expired ? 'var(--ink-dim)' : 'var(--ok)',
        mark: s.copied === sn.id ? 'Copied ✓' : 'Copy link',
        copyLink: () => { try { navigator.clipboard.writeText(sn._real ? sn._url : 'https://' + site.name + '/snapshot/' + sn.id); } catch (e) {}
          this.setState({ copied: sn.id }); clearTimeout(this._ct); this._ct = setTimeout(() => this.setState({ copied: '' }), 1400); },
        regen: () => sn._real ? this.realSnapshotLink(real, sn) : this.runJob('snapshot-link', 'new 24h link · ' + sn.name),
        doDl: () => sn._real ? this.safeOpen(sn._url) : this.runJob('snapshot-download', sn.name) }; }),
      ...(this.computeCaptures ? this.computeCaptures(real, s) : {}),
      ...(this.computeKinstaBackups ? this.computeKinstaBackups(real, s) : { kbShow: false, kbRows: [] }),
      ...(this.computeRegistry ? this.computeRegistry(real, s) : { regGroups: [], regChips: [], rgOpen: false }),
      ...(this.computeTools ? this.computeTools(real, s) : { siteTools: [], thOpen: false, tlOpen: false, tmOpen: false, tnOpen: false }),
      ...(this.computeEditSite ? this.computeEditSite(real, s) : { edsShow: false, edsOpen: false }),
      ...(this.computeEnvEdit ? this.computeEnvEdit(real, s) : { eeOpen: false }),
      dUsers, logChips, logLines,
      ...(real ? this.computeUsersPager(real, s) : { usersQ: '', onUsersQ: () => {}, usersMeta: '', usersPagerShow: false }),
      nsuOpen: !!s.nsuOpen,
      openNsu: () => this.setState({ nsuOpen: true, nsu: { role: 'subscriber' }, nsuMsg: '' }),
      closeNsu: () => this.setState({ nsuOpen: false }),
      nsuWhere: site.name + ' · ' + s.env,
      nsuU: nsu.username || '', onNsuU: e => this.setState(st => ({ nsu: { ...st.nsu, username: e.target.value }, nsuMsg: '' })),
      nsuE: nsu.email || '', onNsuE: e => this.setState(st => ({ nsu: { ...st.nsu, email: e.target.value }, nsuMsg: '' })),
      nsuF: nsu.first || '', onNsuF: e => this.setState(st => ({ nsu: { ...st.nsu, first: e.target.value } })),
      nsuL: nsu.last || '', onNsuL: e => this.setState(st => ({ nsu: { ...st.nsu, last: e.target.value } })),
      nsuP: nsu.password || '', onNsuP: e => this.setState(st => ({ nsu: { ...st.nsu, password: e.target.value } })),
      nsuRoles,
      nsuNotifyMark: nsu.notify ? '✓' : '',
      nsuNotifyToggle: () => this.setState(st => ({ nsu: { ...st.nsu, notify: !(st.nsu && st.nsu.notify) } })),
      nsuMsg: s.nsuMsg || '', nsuHasMsg: !!s.nsuMsg,
      nsuCreate: () => this.createSiteUser(),
      dsuOpen: !!s.dsuOpen,
      closeDsu: () => this.setState({ dsuOpen: false }),
      dsuUsername: dsu.username || '', dsuWhere: site.name + ' · ' + s.env,
      dsuUsers,
      dsuCanDelete: !!dsu.reassign,
      dsuBtnFg: dsu.reassign ? '#fff' : 'var(--ink-dim)',
      dsuBtnBg: dsu.reassign ? 'var(--bad)' : 'var(--panel-2)',
      dsuDelete: () => this.deleteSiteUser(),
      logMeta: real ? (real.logsLoading ? 'Loading…' : logLines.length + ' lines') : logLines.length + ' lines · last 24h',
      // Logs: Live/Archive mode. The archive data slice (list, filters,
      // signed-link downloads) lives in site-detail.js computeLogsArchive —
      // spread AFTER logMeta so its count line overrides in archive mode.
      lmLive: s.logMode !== 'archive', lmArch: s.logMode === 'archive',
      lmLiveBg: s.logMode !== 'archive' ? 'var(--panel-2)' : 'transparent',
      lmLiveFg: s.logMode !== 'archive' ? 'var(--ink)' : 'var(--ink-dim)',
      lmArchBg: s.logMode === 'archive' ? 'var(--panel-2)' : 'transparent',
      lmArchFg: s.logMode === 'archive' ? 'var(--ink)' : 'var(--ink-dim)',
      lmSetLive: () => this.setState({ logMode: 'live' }),
      lmSetArch: () => { this.setState({ logMode: 'archive' }); if (real && this.loadLogsArchive) this.loadLogsArchive(); },
      logsLead: s.logMode === 'archive' ? 'Rotated server logs archived to long-term storage.' : 'Server log files for this environment.',
      ...(this.computeLogsArchive ? this.computeLogsArchive(real, s) : { laGroups: [], laRanges: [], laTypes: [], laLoading: false, laHasError: false, laEmpty: false, laListShow: true, laViewOpen: false, laViewLines: [] }),
      ...(this.computeTlDiff ? this.computeTlDiff(real, s) : { plfShow: false, tlAtNewOpen: false, tlAtEditOpen: false, tlNewChipsShow: false, tlEditChipsShow: false }),
      tlRows: (real ? (real.timeline === null ? [{ uid: 0, text: 'Loading timeline…', who: 'System', when: '' }] : (real.timeline || [])) : (s.timeline || this.TIMELINE_INIT)).map(t => ({ ...t,
        init: t.who.split(' ').map(w => w[0]).join('').slice(0, 2).toUpperCase(),
        // Raw-HTML escape hatch: the DC runtime has no innerHTML binding, so
        // the row's ref injects the server-rendered markdown (or escaped text).
        mdRef: (el) => { if (!el) return;
          const want = t.html || String(t.text || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
          if (el._md !== want) { el._md = want; el.innerHTML = want; } },
        editing: s.tlEdit === t.uid, notEditing: s.tlEdit !== t.uid,
        // Attached files (diffs logged alongside the entry) — clickable chips
        // with +N/−N stats; clicking opens the code-diff dialog.
        files: (((t._raw && t._raw.files) || [])).map((f, i) => ({
          name: String(f.file_path || f.name || 'file').split('/').pop(),
          plus: f.lines_added ? '+' + f.lines_added : '',
          minus: f.lines_removed ? '−' + f.lines_removed : '',
          open: () => this.setState({ plfUid: t.uid, plfIdx: i }) })),
        filesShow: !!((t._raw && t._raw.files) || []).length,
        startEdit: () => this.setState({ tlEdit: t.uid, tlEditText: t.text,
          tlEditFiles: (((t._raw && t._raw.files) || [])).map(f => this.tlFileToPayload(f)),
          tlFilesDirty: false, tlAttachFor: 0 }),
        doneEdit: () => { if (real) { const v = this.state.tlEditText.trim();
          if (v && (v !== t.text || this.state.tlFilesDirty)) this.realTimelineEdit(real, t, v, this.state.tlEditFiles || []);
          this.setState({ tlEdit: 0, tlAttachFor: 0 }); return; }
          this.setState(st => ({ timeline: (st.timeline || this.TIMELINE_INIT).map(x => x.uid === st.tlEdit ? { ...x, text: st.tlEditText.trim() || x.text } : x), tlEdit: 0 })); },
        cancelEdit: () => this.setState({ tlEdit: 0, tlAttachFor: 0 }),
        del: () => { if (real) { this.realTimelineDelete(real, t); return; }
          this.setState(st => ({ timeline: (st.timeline || this.TIMELINE_INIT).filter(x => x.uid !== t.uid) })); } })),
      tlDraft: s.tlDraft, onTlDraft: e => this.setState({ tlDraft: e.target.value }),
      tlEditText: s.tlEditText, onTlEditText: e => this.setState({ tlEditText: e.target.value }),
      tlAddBg: (s.tlDraft || '').trim() ? 'var(--brand)' : 'var(--ink-dim)',
      // The DC runtime binds textarea value like defaultValue, so composer text
      // is driven through refs (same escape hatch the terminal input uses):
      // seed on mount, clear after submit.
      tlDraftRef: (el) => { this._tlDraftEl = el;
        if (el && el._seeded !== true) { el._seeded = true; el.value = this.state.tlDraft || ''; } },
      tlEditRef: (el) => { this._tlEditEl = el;
        // Re-seed whenever a different row enters edit mode.
        if (el && el._forUid !== s.tlEdit) { el._forUid = s.tlEdit; el.value = this.state.tlEditText || ''; el.focus(); } },
      addTl: () => { const v = this.state.tlDraft.trim(); if (!v) return;
        if (real) { this.realTimelineAdd(real, v, this.state.tlNewFiles || []);
          this.setState({ tlDraft: '', tlNewFiles: [], tlAttachFor: 0 });
          if (this._tlDraftEl) { this._tlDraftEl.value = ''; this._tlDraftEl.style.height = 'auto'; }
          return; }
        this.setState(st => ({ timeline: [{ uid: Date.now(), text: v, who: 'Austin Ginder', when: 'just now' }, ...(st.timeline || this.TIMELINE_INIT)], tlDraft: '' })); },
      exportTl: () => { if (real) {
          const blob = new Blob([JSON.stringify({ site: { name: site.name, site_id: real.siteId }, entries: (real.timeline || []).map(t => t._raw || t) }, null, 2)], { type: 'application/json' });
          const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = 'timeline.json'; a.click(); URL.revokeObjectURL(a.href); return; }
        this.runJob('timeline-export', site.name + ' → JSON') }
    };
  }

  // mdi label-icon names → feather-style 24x24 stroke paths (site labels come
  // from monitor-check with an mdi icon name; fall back to the tag glyph).
  LABEL_ICONS = {
    'mdi-tag': 'M20.6 13.4 12 22l-9-9V4a1 1 0 011-1h8zM7.5 7.5h.01',
    'mdi-alert': 'M12 3 2 20h20zM12 9v5M12 17.5h.01',
    'mdi-cancel': 'M12 3a9 9 0 100 18 9 9 0 000-18zM5.6 5.6l12.8 12.8',
    'mdi-swap-horizontal': 'M7 8h13l-3.5-3.5M17 16H4l3.5 3.5',
    'mdi-dns': 'M4 5h16v5H4zM4 14h16v5H4zM7.5 7.5h.01M7.5 16.5h.01',
    'mdi-calendar-remove': 'M4 5h16v16H4zM4 9h16M8 3v4M16 3v4M9.5 14.5l5 3M14.5 14.5l-5 3',
    'mdi-clock-alert': 'M11 3a8 8 0 100 16 8 8 0 000-16zM11 7v4l2.5 2M20 8v4M20 16h.01',
    'mdi-web': 'M12 3a9 9 0 100 18 9 9 0 000-18zM3 12h18M12 3c2.7 2.7 2.7 15.3 0 18-2.7-2.7-2.7-15.3 0-18z',
    'mdi-check': 'M4 12l5 5L20 6',
    'mdi-star': 'M12 3l2.6 5.6 6 .8-4.4 4.2 1.1 6-5.3-3-5.3 3 1.1-6L3.4 9.4l6-.8z',
    'mdi-flag': 'M5 21V4h11l-1.5 4L16 12H5',
    'mdi-lock': 'M6 11h12v9H6zM8 11V8a4 4 0 018 0v3'
  };
  ICONS = {
    home: 'M3 10.5 12 3l9 7.5V20a1 1 0 01-1 1h-5v-6h-6v6H4a1 1 0 01-1-1z',
    chat: 'M21 11.5a8.4 8.4 0 01-12.2 7.5L3 21l2-5.4A8.4 8.4 0 1121 11.5z',
    relay: 'M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9ZM19 16v4M17 18h4',
    sites:'M3 12l9 5 9-5M3 7l9 5 9-5-9-5-9 5z',
    domains: 'M12 3a9 9 0 100 18 9 9 0 000-18zM3 12h18M12 3c2.7 2.7 2.7 15.3 0 18-2.7-2.7-2.7-15.3 0-18z',
    accounts: 'M16 21v-2a4 4 0 00-4-4H6a4 4 0 00-4 4v2M9 11a4 4 0 100-8 4 4 0 000 8zm13 10v-2a4 4 0 00-3-3.87M15 3.13a4 4 0 010 7.75',
    billing: 'M2 6.5A1.5 1.5 0 013.5 5h17A1.5 1.5 0 0122 6.5v11a1.5 1.5 0 01-1.5 1.5h-17A1.5 1.5 0 012 17.5zM2 10h20M6 14.5h4',
    security: 'M12 3l8 3v6c0 4.6-3.2 7.9-8 9-4.8-1.1-8-4.4-8-9V6l8-3z',
    audits: 'M9 3h6v4H9zM6 5H5v16h14V5h-1M9 13.5l2 2 4.5-4.5',
    reports: 'M4 20h16M7 16v-5M12 16V7M17 16v-9',
    archives: 'M3 7h18v4H3zM5 11v9a1 1 0 001 1h12a1 1 0 001-1v-9M10 15h4',
    settings: 'M4 7h9M17 7h3M13 4v6M4 17h3M11 17h9M7 14v6',
    terminal: 'M4 5h16v14H4zM7.5 9l3 3-3 3M12.5 15H17',
    activity: 'M22 12h-4l-3 9L9 3l-3 9H2',
    search: 'M11 4a7 7 0 100 14 7 7 0 000-14zm10 17-5.2-5.2',
    support: 'M12 3a9 9 0 100 18 9 9 0 000-18zm0 14v.01M9.5 9a2.5 2.5 0 115 0c0 1.5-2.5 2-2.5 3.5',
    site: 'M4 5h16v14H4zM4 9h16M7 7h.01',
    quicksave: 'M12 8v4l3 3M12 3a9 9 0 100 18 9 9 0 000-18z',
    servers: 'M4 4h16v6H4zM4 14h16v6H4zM8 7h.01M8 17h.01',
    status: 'M12 3a9 9 0 100 18 9 9 0 000-18zM7.5 12h2l1.5-3 2 6 1.5-3h2'
  };

  CONSOLE_SCRIPT = [
    ['dim', '$ captaincore update-wp @updates-pending --parallel=3'],
    ['ink', '[bloomandbranch.com] Creating quicksave before update…'],
    ['ok',  '[bloomandbranch.com] ✓ Quicksave 8f3c21a'],
    ['ink', '[bloomandbranch.com] Updating gravityforms 2.9.1 → 2.9.4'],
    ['ok',  '[bloomandbranch.com] ✓ gravityforms updated'],
    ['ink', '[harborlightyoga.com] Updating woocommerce 9.8.2 → 9.9.0'],
    ['ok',  '[harborlightyoga.com] ✓ woocommerce updated'],
    ['ink', '[petersonlaw.com] Updating theme kadence 1.2.14 → 1.2.15'],
    ['ok',  '[petersonlaw.com] ✓ kadence updated'],
    ['ink', '[petersonlaw.com] Verifying checksums…'],
    ['ok',  '[petersonlaw.com] ✓ Checksums clean · 0 modified files']
  ];

  componentDidMount() {
    let saved = localStorage.getItem('captaincore-theme');
    if (saved !== 'light' && saved !== 'dark' && saved !== 'system') {
      try { saved = localStorage.getItem('ah-theme'); } catch (e) { saved = null; }
    }
    const pref = (saved === 'light' || saved === 'dark' || saved === 'system') ? saved : 'system';
    try { localStorage.setItem('captaincore-theme', pref); localStorage.removeItem('ah-theme'); } catch (e) {}
    this.setState({ theme: pref });
    this.applyTheme(pref);
    try {
      this._themeMq = window.matchMedia('(prefers-color-scheme: dark)');
      this._onThemeMq = () => { if (this.themePref() === 'system') this.applyTheme('system'); };
      if (this._themeMq.addEventListener) this._themeMq.addEventListener('change', this._onThemeMq);
      else if (this._themeMq.addListener) this._themeMq.addListener(this._onThemeMq);
    } catch (e) {}
    this._onThemeStorage = (e) => {
      if (e.key !== 'captaincore-theme') return;
      let next = null;
      try { next = localStorage.getItem('captaincore-theme'); } catch (err) {}
      const p = (next === 'light' || next === 'dark' || next === 'system') ? next : 'system';
      this.setState({ theme: p });
      this.applyTheme(p);
    };
    window.addEventListener('storage', this._onThemeStorage);
    this.applyBrand();
    // Real users (CC_BOOT injected) start with an empty job list — the design's
    // sample jobs only exist for the DC-editor preview.
    if (window.CC_BOOT) { this.setState({ jobs: [] }); this.initRouter();
      if (this.chatInit) this.chatInit();
      // Resume any provisioning chain orphaned by a reload (v1 polls on load too).
      setTimeout(() => this.pollProviderActions(), 4000);
    }
    // Debug/test handle — lets DevTools and Playwright probes reach the
    // component instance (e.g. seed fake jobs to exercise the dock).
    window.CC = this;
    // Phones start with the rail closed regardless of the stored preference —
    // at ≤760px it renders as an overlay drawer (see the mobile CSS block).
    try { if (localStorage.getItem('cc-nav-hidden') === '1' || this.isMobile()) this.setState({ navHidden: true }); } catch (e) {}
    this.onKey = (e) => {
      if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); this.setState(s => ({ paletteOpen: !s.paletteOpen, palQuery: '', palIdx: 0 })); }
      else if (e.ctrlKey && e.key === '`') { e.preventDefault(); this.setState(s => ({ dockOpen: !s.dockOpen })); }
      else if ((e.metaKey || e.ctrlKey) && e.key === '.') { e.preventDefault(); this.toggleNav(); }
      else if ((e.metaKey || e.ctrlKey) && e.key === 'Enter' && this.state.dockOpen) { e.preventDefault(); this.termRun(); }
      // ⌘⏎ in a timeline composer submits it (the dock check above wins when
      // the terminal is open, so this only fires on the Timeline tab).
      else if ((e.metaKey || e.ctrlKey) && e.key === 'Enter' && e.target === this._tlEditEl) { e.preventDefault(); this.submitTlEdit(); }
      else if ((e.metaKey || e.ctrlKey) && e.key === 'Enter' && e.target === this._tlDraftEl) { e.preventDefault(); this.submitTlDraft(); }
      // Escape peels one layer at a time: rollback sub-dialog → open dropdown →
      // context menu → every dialog (closeAllDialogs) → the console dock.
      else if (e.key === 'Escape') {
        if (this.state.rbComp) this.setState({ rbComp: '' });
        else if (this.state.ddOpen) this.setState({ ddOpen: '', ddQ: '' });
        else if (this.state.ctxMenu) this.setState({ ctxMenu: null });
        else {
          const shut = this.closeAllDialogs();
          if (Object.keys(shut).some(k => this.state[k])) this.setState(shut);
          else if (this.state.dockOpen) this.setState({ dockOpen: false });
        }
      }
      else if (this.state.paletteOpen && e.key === 'ArrowDown') { e.preventDefault(); this.setState(s => ({ palIdx: Math.min(s.palIdx + 1, this.filteredPal(s.palQuery).length - 1) })); }
      else if (this.state.paletteOpen && e.key === 'ArrowUp') { e.preventDefault(); this.setState(s => ({ palIdx: Math.max(s.palIdx - 1, 0) })); }
      else if (this.state.paletteOpen && e.key === 'Enter') { const r = this.filteredPal(this.state.palQuery)[this.state.palIdx]; if (r) this.runPal(r); }
    };
    window.addEventListener('keydown', this.onKey);
    this.hydrate();
    if (this.startSessionWatch) this.startSessionWatch();
    if (this.hydrateHome) this.hydrateHome();
    if (window.CC_BOOT && this.initBulkProgress) this.initBulkProgress();
    this.timer = setInterval(() => this.setState(s => ({ tick: s.tick + 1,
      jobs: s.jobs.map(j => j.state === 'running' && !j.real
        ? (j.pct >= 100 ? { ...j, state: 'done', right: 'just now', pct: 100 } : { ...j, pct: Math.min(100, j.pct + 3 + Math.random() * 7) })
        : j) })), 1800);
  }
  componentWillUnmount() {
    window.removeEventListener('keydown', this.onKey); clearInterval(this.timer); if (this._bulkTimer) clearInterval(this._bulkTimer);
    if (this.stopSessionWatch) this.stopSessionWatch();
    if (this._themeMq && this._onThemeMq) {
      if (this._themeMq.removeEventListener) this._themeMq.removeEventListener('change', this._onThemeMq);
      else if (this._themeMq.removeListener) this._themeMq.removeListener(this._onThemeMq);
    }
    if (this._onThemeStorage) window.removeEventListener('storage', this._onThemeStorage);
  }
  componentDidUpdate() {
    this.applyBrand();
    if (this._routerReady) this.syncUrl();
    // Sticky-bottom like a real terminal: only follow output while the user
    // is parked at the bottom; a manual scroll up releases the pin until they
    // scroll back down (tracked by the consoleRef scroll listener).
    if (this._consoleEl && this._consolePinned) this._consoleEl.scrollTop = this._consoleEl.scrollHeight;
    // Intercom's launcher and the activity dock share the bottom-right corner
    // (customer sessions only — admin pages ship zero Intercom bytes). Hide
    // the launcher while the dock is open and restore it on close; a
    // messenger window the customer already opened is left alone. Chosen over
    // moving the bubble left (collides with the sidebar user card and the
    // switch-back pill) or permanently offsetting the dock (wastes the corner
    // for every session that never opens chat).
    if (window.Intercom && !!this.state.dockOpen !== !!this._dockWasOpen) {
      try { window.Intercom('update', { hide_default_launcher: !!this.state.dockOpen }); } catch (e) {}
    }
    this._dockWasOpen = this.state.dockOpen;
    // Focus the command palette input the moment it opens (autofocus only
    // fires on first page load, not on dynamic mount).
    if (this.state.paletteOpen && !this._palWasOpen) {
      const el = document.querySelector('input[placeholder^="Search sites, domains, accounts"]');
      if (el) el.focus();
    }
    this._palWasOpen = this.state.paletteOpen;
    // Any dropdown/facet keyed on ddOpen has a search input that mounts with it
    // (autofocus only fires on first page load) — focus it the moment it opens.
    if (this.state.ddOpen && this.state.ddOpen !== this._ddWasOpen) {
      const el = document.querySelector('input[placeholder="Filter…"], input[placeholder="Filter types…"], input[placeholder^="Search"]');
      if (el) el.focus();
    }
    this._ddWasOpen = this.state.ddOpen;
    // The "+ Filter" builder mounts its search input only after a category is
    // picked (ddCat), while ddOpen stays 'addFilter' — focus on that step too.
    if (this.state.ddCat && this.state.ddCat !== this._ddCatWas) {
      const el = document.querySelector('input[placeholder="Filter…"]');
      if (el) el.focus();
    }
    this._ddCatWas = this.state.ddCat;
  }

  osTheme() {
    try { return matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'; }
    catch (e) { return 'light'; }
  }

  themePref() {
    const t = this.state.theme;
    return (t === 'light' || t === 'dark' || t === 'system') ? t : 'system';
  }

  applyTheme(pref) {
    const p = (pref === 'light' || pref === 'dark' || pref === 'system') ? pref : this.themePref();
    document.documentElement.dataset.theme = p === 'system' ? this.osTheme() : p;
  }

  setThemePref(pref) {
    const p = (pref === 'light' || pref === 'dark') ? pref : 'system';
    try { localStorage.setItem('captaincore-theme', p); } catch (e) {}
    this.setState({ theme: p });
    this.applyTheme(p);
  }

  toggleTheme() {
    // Click is light ↔ dark only. System stays a right-click pick. From
    // System, flip whatever the OS is showing now and lock that.
    const now = this.themePref() === 'system' ? this.osTheme() : this.themePref();
    this.setThemePref(now === 'light' ? 'dark' : 'light');
  }

  // Right-click on the Sites view toggle: pick which view /sites opens in
  // (persisted per browser; the theme-toggle ctx-menu pattern). Picking also
  // switches to that view immediately.
  openSitesViewMenu(e) {
    let cur = 'table';
    try { cur = localStorage.getItem('cc-sites-view') || 'table'; } catch (err) {}
    const mark = (id, label) => (cur === id ? '✓ ' : '') + label;
    this.openCtxMenu(e, [['table', 'Table'], ['cards', 'Cards'], ['list', 'List']].map(([id, label]) => ({
      label: mark(id, 'Default: ' + label), active: cur === id,
      act: () => { try { localStorage.setItem('cc-sites-view', id); } catch (err) {} this.setState({ view: id }); }
    })));
  }

  openThemeMenu(e) {
    const cur = this.themePref();
    const mark = (id, label) => (cur === id ? '✓ ' : '') + label;
    this.openCtxMenu(e, [
      { label: mark('system', 'System'), active: cur === 'system', act: () => this.setThemePref('system') },
      { label: mark('light', 'Light'), active: cur === 'light', act: () => this.setThemePref('light') },
      { label: mark('dark', 'Dark'), active: cur === 'dark', act: () => this.setThemePref('dark') }
    ]);
  }

  // Timeline composer submits, shared by the buttons and the ⌘⏎ handler.
  submitTlDraft() {
    const real = this._detail;
    const v = (this.state.tlDraft || '').trim();
    if (!real || !v) return;
    this.realTimelineAdd(real, v);
    this.setState({ tlDraft: '' });
    if (this._tlDraftEl) { this._tlDraftEl.value = ''; this._tlDraftEl.style.height = 'auto'; }
  }

  submitTlEdit() {
    const real = this._detail;
    const row = real && (real.timeline || []).find(x => x.uid === this.state.tlEdit);
    const v = (this.state.tlEditText || '').trim();
    if (!real || !row) return;
    if (v && v !== row.text) this.realTimelineEdit(real, row, v);
    this.setState({ tlEdit: 0 });
  }

  // ── Site-detail tabs: five GROUPS over the same twelve leaves ──────────
  // `state.siteTab` holds the LEAF (backups, timeline, …) — that is also the
  // URL segment, so old bookmarks keep resolving and every `tab*` flag and
  // lazy-load below is unchanged. The tab bar shows the leaf's group; a second
  // pill row picks the leaf within it.
  SITE_TAB_GROUPS = [
    { id: 'overview',  label: 'Overview',  leaves: [['overview', 'Overview']] },
    { id: 'stats',     label: 'Stats',     leaves: [['stats', 'Stats']] },
    { id: 'inventory', label: 'Inventory', leaves: [['plugins', 'Plugins'], ['themes', 'Themes'], ['sitedomains', 'Domains'], ['registry', 'Registry'], ['files', 'Files']] },
    // Users stays TOP-LEVEL on purpose. Grouping buys the most for tabs you
    // skip past; Users is the opposite — "pick a site → Users → Login as" is a
    // spoken instruction to customers, so it must stay one click and one word.
    { id: 'users',     label: 'Users',     leaves: [['users', 'Users']] },
    { id: 'history',   label: 'History',   leaves: [['versions', 'Versions'], ['backups', 'Backups'], ['snapshots', 'Snapshots'], ['captures', 'Captures']] },
    // Timeline leads: it renders from already-loaded data, while Logs needs a
    // slow ssh fetch — defaulting the Activity group to Logs felt broken.
    { id: 'activity',  label: 'Activity',  leaves: [['timeline', 'Timeline'], ['logs', 'Logs'], ['scheduled', 'Scheduled']] },
    // Sites on our own servers only (hosting.js decides; hidden otherwise).
    { id: 'hosting',   label: 'Hosting',   leaves: [['hosting', 'Hosting'], ['apm', 'APM']] }
  ];
  // 'addons' was the pre-grouping name for the plugins/themes pair — keep the
  // alias so links minted before the reorg still land somewhere sensible.
  SITE_TAB_ALIASES = { addons: 'plugins' };

  siteLeaf(tab) {
    const t = this.SITE_TAB_ALIASES[tab] || tab || 'overview';
    return this.SITE_TAB_GROUPS.some(g => g.leaves.some(([id]) => id === t)) ? t : 'overview';
  }

  siteGroupOf(leaf) {
    return this.SITE_TAB_GROUPS.find(g => g.leaves.some(([id]) => id === leaf)) || this.SITE_TAB_GROUPS[0];
  }

  // Single entry point for switching site tabs: normalizes the leaf, keeps
  // addonKind in step (the addons list still reads it), and fires that leaf's
  // lazy load.
  goSiteTab(tab) {
    const leaf = this.siteLeaf(tab);
    const patch = { siteTab: leaf };
    if (leaf === 'plugins' || leaf === 'themes') patch.addonKind = leaf;
    this.setState(patch);
    if (!this._detail) return;
    const load = { logs: 'loadLogs', registry: 'loadRegistry', stats: 'loadStats',
      versions: 'loadQuicksaves', backups: 'loadBackups', snapshots: 'loadSnapshots',
      captures: 'loadCaptures', timeline: 'loadTimeline', files: 'loadFiles', hosting: 'loadHosting', apm: 'loadApm' }[leaf];
    if (load && this[load]) this[load]();
  }

  // Bar-chart tooltip anchoring, shared by the Stats and Mailgun-usage charts.
  // The tooltip snaps to the hovered COLUMN (Chart.js behavior, matching v1)
  // instead of trailing the cursor: horizontal center of the bar, vertical top
  // edge, both relative to the position:relative plot area. The result is
  // clamped so a bar at either end doesn't push the bubble out of the card.
  // Returns a state patch for `<prefix>Idx/X/Y`.
  barAnchor(e, prefix, idx) {
    const el = e.currentTarget;
    const plot = el.parentElement;
    const half = 90; // ~half the widest tooltip; keeps the bubble inside the plot
    const cx = el.offsetLeft + el.offsetWidth / 2;
    const max = Math.max(half, (plot ? plot.clientWidth : cx) - half);
    return {
      [prefix + 'Idx']: idx,
      [prefix + 'X']: Math.round(Math.min(Math.max(cx, half), max)),
      [prefix + 'Y']: Math.round(el.offsetTop - 8)
    };
  }

  toggleNav() {
    this.setState(st => {
      const v = !st.navHidden;
      // A phone toggle is a drawer open/close, not a preference — don't let it
      // overwrite the desktop rail setting.
      if (!this.isMobile()) { try { localStorage.setItem('cc-nav-hidden', v ? '1' : '0'); } catch (e) {} }
      return { navHidden: v };
    });
  }

  // ONE right-click menu definition for a fleet site, shared by every surface
  // that shows one — Sites table rows, cards, list sections, the pinned strip
  // chips and the home pinned rows. Menu and row can't drift (the Minn rule).
  siteCtxEntries(x) {
    return [
      { label: 'Open site', act: () => this.openSite(x.id) },
      ...this.siteLoginEntries(x),
      { label: this.pinnedIds().indexOf(String(x.id)) === -1 ? 'Pin to top' : 'Unpin', act: () => this.togglePin(x.id) },
      { label: 'Visit site ↗', act: () => window.open('https://' + x.name, '_blank') },
      { label: 'Open terminal', act: () => this.setState({ dockOpen: true }) },
      { label: 'Copy domain', act: () => this.ctxCopy(x.name, 'domain') }
    ];
  }

  // Login entries split per environment: Production always, Staging only when
  // the site has one (`envs` is the 'Prod · Staging' summary string).
  siteLoginEntries(x) {
    const login = (env) => () => { if (this._hydrated) this.magicLogin(x.id, env); else this.runJob('magiclogin', x.name); };
    const hasStaging = String(x.envs || '').indexOf('Staging') !== -1;
    return hasStaging
      ? [{ label: 'Login to Production ↗', act: login('production') }, { label: 'Login to Staging ↗', act: login('staging') }]
      : [{ label: 'Login to WordPress ↗', act: login('production') }];
  }

  // Screenshot thumbs 404 on the public bucket whenever a site has never been
  // captured (or its stored base is stale). `hasThumb` only proves a URL could
  // be BUILT, so the <img> still mounts and the browser paints its own broken
  // -image glyph on top of the placeholder underneath. The DC runtime has no
  // onError prop, so bind natively via ref and hide the img — visibility
  // (not display) so a later successful load can un-hide the same node.
  thumbFallbackRef(el) {
    if (!el || el._ccThumbBound) return;
    el._ccThumbBound = true;
    el.addEventListener('error', () => { el.style.visibility = 'hidden'; });
    el.addEventListener('load', () => { el.style.visibility = 'visible'; });
    if (el.complete && el.naturalWidth === 0) el.style.visibility = 'hidden';
  }

  pinnedIds() {
    if (!this._pinnedIds) {
      try { this._pinnedIds = JSON.parse(localStorage.getItem('cc-pinned-sites') || '[]'); } catch (e) { this._pinnedIds = []; }
      if (!Array.isArray(this._pinnedIds)) this._pinnedIds = [];
    }
    return this._pinnedIds;
  }

  togglePin(id) {
    id = String(id);
    const ids = this.pinnedIds().slice();
    const i = ids.indexOf(id);
    if (i === -1) ids.unshift(id); else ids.splice(i, 1);
    this._pinnedIds = ids;
    try { localStorage.setItem('cc-pinned-sites', JSON.stringify(ids)); } catch (e) {}
    this.setState({});
  }

  // ── Context menus (Minn pattern) ── entries are built from each row's own
  // actions so the menu can never drift from the row.
  openCtxMenu(e, entries) {
    e.preventDefault(); e.stopPropagation();
    const w = 230, h = 10 + entries.length * 37;
    this.setState({ ctxMenu: {
      x: Math.max(8, Math.min(e.clientX, window.innerWidth - w - 12)),
      y: Math.max(8, Math.min(e.clientY, window.innerHeight - h - 12)),
      entries } });
  }

  closeCtxMenu() { if (this.state.ctxMenu) this.setState({ ctxMenu: null }); }

  // ── Sortable table headers (Minn pattern) ── cols: [{label, k?, val?}].
  // Emits header cells with direction arrows; clicking toggles asc/desc on the
  // per-route sort state key. sortRows applies the matching state to a list.
  mkSortCols(stateKey, cols) {
    const cur = this.state[stateKey] || { k: '', d: 1 };
    return cols.map(c => ({ label: c.label,
      arrow: c.k && cur.k === c.k ? (cur.d === 1 ? ' ↑' : ' ↓') : '',
      fg: c.k && cur.k === c.k ? 'var(--ink)' : 'var(--ink-dim)',
      cursor: c.k ? 'pointer' : 'default',
      go: c.k ? () => { const p = this.state[stateKey] || { k: '', d: 1 };
        this.setState({ [stateKey]: { k: c.k, d: p.k === c.k ? -p.d : 1 } }); } : () => {} }));
  }

  sortRows(stateKey, cols, list) {
    const cur = this.state[stateKey] || { k: '', d: 1 };
    if (!cur.k) return list;
    const col = cols.find(c => c.k === cur.k);
    if (!col || !col.val) return list;
    return list.slice().sort((a, b) => {
      const va = col.val(a), vb = col.val(b);
      const r = (typeof va === 'number' && typeof vb === 'number') ? va - vb
        : String(va).localeCompare(String(vb), undefined, { numeric: true, sensitivity: 'base' });
      return r * cur.d;
    });
  }

  // WP kses/ent2ncr stores "&" as &#038;. Interpolated text then shows the
  // entity literally. Decode before putting names on screen.
  decodeHtml(s) {
    if (s == null) return '';
    const t = String(s);
    if (!/[<&>]|&#/.test(t)) return t;
    const el = document.createElement('textarea');
    el.innerHTML = t;
    return el.value;
  }

  ctxCopy(text, label) {
    if (navigator.clipboard) navigator.clipboard.writeText(text).then(() => this.toast('Copied ' + label + '.', { kind: 'success' })).catch(() => {});
  }
  applyBrand() { document.documentElement.style.setProperty('--brand', (window.CC_BOOT && window.CC_BOOT.brandColor) || this.props.brandColor || '#3b82c4'); }

  isMobile() { return (window.innerWidth || 0) <= 760; }

  // On phones the rail is an overlay drawer, so picking a destination closes it.
  go(route) { return () => this.setState({ route, paletteOpen: false, ctxMenu: null, ...(this.isMobile() ? { navHidden: true } : {}) }); }

  navItem(id, label, icon) {
    const active = this.state.route === id || (id === 'servers' && (this.state.route === 'server' || this.state.route === 'container'));
    const count = id === 'chat' ? (this._chat && this._chat.counts ? this._chat.counts.waiting : 0)
      : id === 'support' ? (this._chat && this._chat.kind !== 'relay' ? this._chat.list.reduce((n, x) => n + (x.unread || 0), 0) : 0)
      // AI Relay: operators see what is open, customers their unread replies.
      : id === 'relay' ? (this._chat && this._chat.relayCounts ? Number(this._chat.relayCounts.open !== undefined ? this._chat.relayCounts.open : this._chat.relayCounts.unread) || 0 : 0)
      : this._hydrated ? (id === 'sites' ? this.FLEET.length : id === 'domains' ? this.DOMAINS.length : 0) : 0;
    return { id, label, icon: this.ICONS[icon || id],
      fg: active ? 'var(--brand-ink)' : 'var(--ink-dim)',
      bg: active ? 'var(--brand-soft)' : 'transparent',
      count: count ? count.toLocaleString() : '', countDisplay: count ? 'inline-block' : 'none',
      go: this.go(id) };
  }

  filteredPal(q) {
    const role = (window.CC_BOOT && window.CC_BOOT.dcRole) || this.props.role || 'operator';
    const items = (this._hydrated || window.CC_BOOT) ? this.realPalItems(role) : [
      { label: 'bloomandbranch.com', sub: 'Kinsta · Production + Staging', kind: 'site', icon: this.ICONS.site, act: 'site', sid: 'bloom' },
      { label: 'harborlightyoga.com', sub: 'Kinsta · Production', kind: 'site', icon: this.ICONS.site, act: 'site', sid: 'harbor' },
      { label: 'petersonlaw.com', sub: 'WP Engine · Production + Staging', kind: 'site', icon: this.ICONS.site, act: 'site', sid: 'peterson' },
      { label: 'cascadecoffeeroasters.com', sub: 'Kinsta · Production', kind: 'site', icon: this.ICONS.site, act: 'site', sid: 'cascade' },
      { label: 'thewildflowerpantry.com', sub: 'DNS active · Hover', kind: 'domain', icon: this.ICONS.domains, act: 'domain', did: 'wildflowerd' },
      { label: 'midwestmakersmarket.com', sub: 'DNS active · Spaceship', kind: 'domain', icon: this.ICONS.domains, act: 'domain', did: 'midwestd' },
      { label: 'Bloom & Branch', sub: 'Pro · 2 sites', kind: 'account', icon: this.ICONS.accounts, act: 'account', aid: 'bloom' },
      { label: 'Open terminal', sub: 'Streamed console on any site', kind: 'command', icon: this.ICONS.terminal, act: 'dock' },
      { label: 'New quicksave on…', sub: 'Git snapshot of a site', kind: 'command', icon: this.ICONS.quicksave, act: 'dock' },
      { label: 'Go to Billing → Invoices', sub: '', kind: 'command', icon: this.ICONS.billing, act: 'billing' },
      ...(role === 'operator' ? [
        { label: 'Go to Security → Coverage', sub: 'Fleet audit coverage', kind: 'command', icon: this.ICONS.security, act: 'security' },
        { label: 'Go to Security → Core', sub: 'Core probe results', kind: 'command', icon: this.ICONS.security, act: 'security-core' },
        { label: 'Go to Security → Signals', sub: 'Security signals needing attention', kind: 'command', icon: this.ICONS.security, act: 'security-signals' },
        { label: 'Go to Billing → Renewals', sub: 'Upcoming renewals and the 12-month forecast', kind: 'command', icon: this.ICONS.billing, act: 'billing-renewals' },
        { label: 'Bulk tools on filtered sites…', sub: 'sync · deploy defaults · https · backup', kind: 'command', icon: this.ICONS.sites, act: 'sites' }
      ] : [])
    ];
    const needle = q.trim().toLowerCase();
    if (!needle) return items.slice(0, 8);
    const hits = items.filter(i => (i.label + ' ' + i.sub + ' ' + i.kind).toLowerCase().includes(needle));
    // Commands rank ahead of sites/domains/accounts once a query is typed: a
    // fleet with eight "help…" domains would otherwise bury "Help & shortcuts"
    // past the cap. The rest interleave by kind (site, domain, account, …) so
    // a name shared by many sites still leaves the matching account and
    // domain within the eight rows.
    const byKind = {};
    hits.filter(i => i.kind !== 'command').forEach(i => (byKind[i.kind] = byKind[i.kind] || []).push(i));
    const lanes = ['site', 'domain', 'account'].concat(Object.keys(byKind).filter(k => !['site', 'domain', 'account'].includes(k)))
      .map(k => byKind[k] || []).filter(l => l.length);
    const mixed = [];
    for (let i = 0; lanes.some(l => i < l.length); i++) lanes.forEach(l => { if (i < l.length) mixed.push(l[i]); });
    return [...hits.filter(i => i.kind === 'command'), ...mixed].slice(0, 8);
  }
  runPal(r) {
    if (r.act === 'navtoggle') { this.toggleNav(); this.setState({ paletteOpen: false }); }
    else if (r.act === 'help') this.setState({ paletteOpen: false, helpOpen: true });
    else if (r.act === 'dock') this.setState({ dockOpen: true, paletteOpen: false });
    else if (r.act === 'site') this.openSite(r.sid);
    else if (r.act === 'domain') this.openDomain(r.did);
    else if (r.act === 'account') this.openAccount(r.aid);
    else if (r.act === 'security-core') this.setState({ route: 'security', secTab: 'core', paletteOpen: false });
    else if (r.act === 'security-signals') this.setState({ route: 'security', secTab: 'signals', paletteOpen: false });
    else if (r.act === 'billing-renewals') this.setState({ route: 'billing', billTab: 'renewals', paletteOpen: false });
    else this.setState({ route: r.act, paletteOpen: false });
  }

  renderVals() {
    const role = (window.CC_BOOT && window.CC_BOOT.dcRole) || this.props.role || 'operator';
    const variant = this.props.shellVariant ?? 'rail';
    const s = this.state;
    const isOp = role === 'operator';
    const hour = new Date().getHours();
    const dayPart = hour < 12 ? 'morning' : hour < 17 ? 'afternoon' : 'evening';
    const userName = (window.CC_BOOT && window.CC_BOOT.userFirstName) || (isOp ? 'Austin' : 'Kara');

    const primary = isOp
      ? [this.navItem('home', 'Home'), this.navItem('sites', 'Sites'), this.navItem('domains', 'Domains'), this.navItem('accounts', 'Accounts'), this.navItem('billing', 'Billing')]
      : [this.navItem('home', 'Home'), this.navItem('sites', 'Sites'), this.navItem('domains', 'Domains'), this.navItem('accounts', 'Accounts'), this.navItem('billing', 'Billing'), this.navItem('reports', 'Reports')];
    // Customers with chat get their conversation history as a page.
    const supportOn = !isOp && window.CC_BOOT && window.CC_BOOT.chat && window.CC_BOOT.chat.enabled && !window.CC_BOOT.chat.operator;
    if (supportOn) primary.push(this.navItem('support', 'Support', 'chat'));
    // AI Relay: build or change something, answered within a day (on Chat).
    const relayOn = !!(window.CC_BOOT && window.CC_BOOT.chat && window.CC_BOOT.chat.enabled);
    if (relayOn) primary.splice(2, 0, this.navItem('relay', 'AI Relay'));
    const chatNav = isOp && window.CC_BOOT && window.CC_BOOT.chat && window.CC_BOOT.chat.enabled ? [this.navItem('chat', 'Chat')] : [];
    const operate = [...chatNav, this.navItem('security', 'Security'), this.navItem('audits', 'Site Audits', 'audits'), this.navItem('activity', 'Activity'), this.navItem('reports', 'Reports'), this.navItem('archives', 'Archives'), this.navItem('servers', 'Servers'), this.navItem('status', 'Status')];

    // When booted (real app), never show design sample counts — '…' until
    // hydration lands, then real numbers. Samples remain for the DC editor.
    const booted = !!window.CC_BOOT;
    const launcher = (isOp ? [
      { label: 'Sites', desc: 'Fleet list, filters, bulk tools', meta: this._hydrated ? String(this.FLEET.length) : (booted ? '…' : '128'), icon: this.ICONS.sites, act: 'sites', acc: 'sites' },
      { label: 'Domains & DNS', desc: 'Zones, registrar, email', meta: this._hydrated ? String(this.DOMAINS.length) : (booted ? '…' : '94'), icon: this.ICONS.domains, act: 'domains', acc: 'domains' },
      { label: 'Security', desc: 'Vulnerabilities, signals, checksums, coverage, core', meta: this._homeThreats ? this._homeThreats.total_threats + ' open' : (booted ? '…' : '2 open'), icon: this.ICONS.security, act: 'security', acc: 'security' },
      { label: 'Billing', desc: 'Invoices, plans, subscriptions', meta: booted ? '' : '$12.4k/mo', icon: this.ICONS.billing, act: 'billing', acc: 'billing' },
      { label: 'Activity', desc: 'Fleet-wide event log', meta: this._activity ? String(this._activity.filter(a => a.t && !/\dd$/.test(a.t)).length) + ' today' : (booted ? '…' : '14 today'), icon: this.ICONS.activity, act: 'activity', acc: 'terminal' }
    ] : [
      { label: 'My sites', desc: 'Backups, updates, stats', meta: this._hydrated ? String(this.FLEET.length) : (booted ? '…' : '4'), icon: this.ICONS.sites, act: 'sites', acc: 'sites' },
      { label: 'Domains', desc: 'DNS and email forwarding', meta: this._hydrated ? String(this.DOMAINS.length) : (booted ? '…' : '6'), icon: this.ICONS.domains, act: 'domains', acc: 'domains' },
      { label: 'Billing', desc: 'Invoices and payment methods', meta: booted ? '' : '1 due', icon: this.ICONS.billing, act: 'billing', acc: 'billing' },
      { label: 'Reports', desc: 'Monthly maintenance summaries', meta: booted ? '' : 'June ready', icon: this.ICONS.reports, act: 'reports', acc: 'reports' },
      supportOn
        ? { label: 'Get help', desc: 'Message us or look back at past conversations', meta: '', icon: this.ICONS.support, act: 'support', acc: 'terminal' }
        : { label: 'Get help', desc: 'Invite a teammate or contact us', meta: '', icon: this.ICONS.support, act: 'accounts', acc: 'terminal' }
    ]).map(l => ({ ...l,
      // Per-section accent hue on the icon chip (falls back to brand blue).
      chipBg: l.acc ? 'color-mix(in srgb,var(--acc-' + l.acc + ') 13%,transparent)' : 'var(--brand-soft)',
      chipFg: l.acc ? 'var(--acc-' + l.acc + ')' : 'var(--brand-ink)',
      // Shimmer instead of '…' while hydrating.
      metaSkel: l.meta === '…', meta: l.meta === '…' ? '' : l.meta,
      go: l.act === 'dock' ? () => this.setState({ dockOpen: true }) : this.go(l.act) }));
    // One flag drives the home skeleton placeholders (attention/activity/pinned).
    const homeSkel = booted && !this._hydrated;

    const attention = (this._hydrated ? this.realAttention(isOp) : booted ? [] : isOp ? [
      { dot: 'var(--bad)', title: '2 plugin vulnerabilities across 5 sites', sub: 'gravityforms 2.9.1 (high) · woocommerce 9.8.2 (medium)', action: 'Review', act: 'security' },
      { dot: 'var(--warn)', title: '14 sites have updates pending', sub: 'Steer queue ready · last fleet update ran 6 days ago', action: 'Update', act: 'sites' },
      { dot: 'var(--warn)', title: 'harborlightyoga.com expires in 12 days', sub: 'Auto-renew is off at Hover', action: 'Renew', act: 'domains' },
      { dot: 'var(--ink-dim)', title: '3 sites are unassigned to an account', sub: 'Imported from Kinsta on Jul 9', action: 'Assign', act: 'accounts' }
    ] : [
      { dot: 'var(--warn)', title: 'Invoice #4482 is due July 22', sub: '$68.00 · Visa ··4242 on file — pay in one click', action: 'Pay', act: 'billing' },
      { dot: 'var(--ok)', title: 'Your June maintenance report is ready', sub: 'bloomandbranch.com · 9 plugin updates, 99.98% uptime', action: 'View', act: 'reports' },
      { dot: 'var(--ink-dim)', title: 'Backups healthy on all 4 sites', sub: 'Most recent quicksave 2 hours ago', action: 'Details', act: 'sites' }
    ]).map(a => ({ ...a, go: this.go(a.act) }));

    const jobsBase = isOp ? s.jobs : s.jobs.filter(j => !/\d sites/.test(j.target));
    // A job row on Home opens the site it targets when the target is one
    // fleet site (a provisioning job names the new site); anything else
    // (a bulk "12 sites" run, a preview row) opens the console instead.
    const siteByName = name => (this._hydrated && name) ? (this.FLEET || []).find(f => f.name === String(name).trim().toLowerCase()) : null;
    const jobs = jobsBase.map(j => ({ ...j, pct: Math.round(j.pct),
      go: () => { const f = siteByName(j.target); if (f) this.openSite(String(f.id)); else this.setState({ dockOpen: true, jobSel: j.id }); },
      right: j.state === 'running' ? Math.round(j.pct) + '%' : j.right,
      running: j.state === 'running',
      fg: j.state === 'running' ? 'var(--brand-ink)' : 'var(--ink-dim)',
      dot: j.state === 'running' ? 'var(--brand)' : j.state === 'error' ? 'var(--bad)' : 'var(--ok)',
      dotAnim: j.state === 'running' ? 'ccpulse 1.4s ease infinite' : 'none',
      rowBg: s.jobSel === j.id ? 'var(--panel-2)' : 'transparent',
      // Picking a terminal session also adopts its target set, so the next
      // command runs against that session's environments — and focuses the
      // command input so typing works immediately.
      pick: () => {
        this.setState(j.session ? { jobSel: j.id, termSel: j.session.split(',') } : { jobSel: j.id });
        if (this._termEl) this._termEl.focus({ preventScroll: true });
      },
      // Right-click on a real job → Copy output (v1's copyJobStream) once the
      // stream has anything, plus Cancel while RUNNING (v1's killCommand).
      // Preview rows keep the browser menu. (j is the source entry: state,
      // not the mapped `running` flag.)
      ctx: (e) => { if (!j.real) return;
        const entries = [];
        if (this.jobOutputText(j.id)) entries.push({ label: 'Copy output', act: () => this.copyJobOutput(j.id) });
        if (j.state === 'running') entries.push({ label: 'Cancel job', danger: true, act: () => this.cancelJob(j.id) });
        if (entries.length) this.openCtxMenu(e, entries); } }));
    // Dock job strip (Minn mockup): running rows first. The dock is
    // bottom-anchored with height:auto, so every row grows it UPWARD; the
    // strip caps at a few rows ("+ N more" expands) so a busy fleet can't
    // swallow the console — but running jobs always stay visible.
    const dockSorted = [...jobs.filter(j => j.running), ...jobs.filter(j => !j.running)];
    const DOCK_JOB_CAP = 4;
    const dockRunning = dockSorted.filter(j => j.running);
    const dockJobs = (s.dockJobsAll || dockSorted.length <= DOCK_JOB_CAP) ? dockSorted
      : dockRunning.length >= DOCK_JOB_CAP ? dockRunning
      : dockSorted.slice(0, DOCK_JOB_CAP);

    // Design-preview rows (pre-boot only). Real data arrives already shaped by
    // activityRow(); demo rows carry just {t,text,user,type} so normalize both
    // through activityRow-compatible defaults for the avatar fields.
    const demoAct = arr => arr.map(r => ({ ...r,
      textParts: [{ text: r.text, isText: true, isLink: false }], canGo: false, cursor: 'default', go: () => {},
      user: r.user || 'System', type: r.type || '',
      hasAvatar: false, isSystem: !r.user, showInitials: !!r.user,
      initials: (r.user || '').split(/\s+/).slice(0, 2).map(w => w[0]).join('').toUpperCase() || '·' }));
    const activity = this._activity ? this._activity.map(r => this.activityLinkVals(r)) : booted ? [] : isOp ? demoAct([
      { t: '2m', text: 'Quicksave 8f3c21a on bloomandbranch.com — 3 files changed', user: 'Austin', type: 'Site' },
      { t: '18m', text: 'Deployed staging → production on petersonlaw.com', user: 'Austin', type: 'Deploy' },
      { t: '1h', text: 'Mailgun sending verified for thewildflowerpantry.com', type: 'Email' },
      { t: '3h', text: 'kara@petersonlaw.com accepted invite to Peterson Law', user: 'Kara', type: 'Account' },
      { t: '5h', text: 'Restic backup completed on 128 sites — 0 failures', type: 'Site' },
      { t: '8h', text: 'DNS zone imported for midwestmakersmarket.com (14 records)', user: 'Austin', type: 'DNS' }
    ]) : demoAct([
      { t: '2h', text: 'Quicksave created on bloomandbranch.com — 3 files changed', type: 'Site' },
      { t: '6h', text: 'Nightly backup completed on all 4 sites', type: 'Site' },
      { t: '1d', text: 'gravityforms updated 2.9.1 → 2.9.4 on bloomandbranch.com', type: 'Site' },
      { t: '2d', text: 'June maintenance report sent to 2 recipients', type: 'Site' },
      { t: '4d', text: 'DNS record added on harborlightyoga.com (TXT · verification)', user: 'Austin', type: 'DNS' }
    ]);

    const pinned = (this._hydrated ? this.realPinned() : booted ? [] : isOp ? [
      { id: 'bloom', name: 'bloomandbranch.com', sub: 'Kinsta · 6.8.1 · 12.4k visits/wk', health: 'Vulnerability', dot: 'var(--bad)' },
      { id: 'peterson', name: 'petersonlaw.com', sub: 'WP Engine · 6.8.1 · 3.1k visits/wk', health: 'Updates pending', dot: 'var(--warn)' },
      { id: 'cascade', name: 'cascadecoffeeroasters.com', sub: 'Kinsta · 6.8.0 · 8.9k visits/wk', health: 'Healthy', dot: 'var(--ok)' },
      { id: 'harbor', name: 'harborlightyoga.com', sub: 'Kinsta · 6.8.1 · 1.7k visits/wk', health: 'Vulnerability', dot: 'var(--bad)' }
    ] : [
      { id: 'bloom', name: 'bloomandbranch.com', sub: '6.8.1 · backed up 2h ago', health: 'Healthy', dot: 'var(--ok)' },
      { id: 'harbor', name: 'harborlightyoga.com', sub: '6.8.1 · backed up 6h ago', health: 'Updates pending', dot: 'var(--warn)' },
      { id: 'wildflower', name: 'thewildflowerpantry.com', sub: '6.8.1 · backed up 6h ago', health: 'Healthy', dot: 'var(--ok)' },
      { id: 'lakeside', name: 'lakesideinn.com', sub: '6.8.1 · backed up 6h ago', health: 'Healthy', dot: 'var(--ok)' }
    ]).map(p => ({ ...p, mono: p.name.slice(0, 2).toUpperCase(), go: () => this.openSite(p.id),
      ctx: (e) => this.openCtxMenu(e, this.siteCtxEntries(p)) }));

    const listVals = this.computeList(s, isOp);
    const detailVals = this.computeDetail(s);
    const domainsVals = this.computeDomains(s, isOp);
    const domainVals = this.computeDomain(s);
    const accountsVals = this.computeAccounts(s, isOp);
    const accountVals = this.computeAccount(s);
    const billingVals = this.computeBilling(s);
    const securityVals = this.computeSecurity(s);
    const auditsVals = this.computeAudits(s);
    const reportsVals = this.computeReports(s, isOp);
    const archivesVals = this.computeArchives(s);
    const serversVals = isOp ? { ...this.computeServers(s), ...this.computeServerDetail(s), ...this.computeContainer(s) } : {};
    const settingsVals = this.computeSettings(s);
    const profileVals = this.computeProfile(s);

    let consoleLines;
    // Real users (CC_BOOT injected) get the live console immediately — the
    // scripted mock only plays in the design/DC-editor preview (no CC_BOOT).
    if (window.CC_BOOT || this._hydrated) {
      consoleLines = this.realConsoleLines();
    } else {
      const scriptLen = this.CONSOLE_SCRIPT.length;
      const total = s.tick + 8;
      consoleLines = [];
      for (let i = Math.max(0, total - 30); i < total; i++) {
        const [k, text] = this.CONSOLE_SCRIPT[i % scriptLen];
        consoleLines.push({ text, fg: k === 'ok' ? 'var(--ok)' : k === 'dim' ? 'var(--ink-dim)' : 'var(--ink)' });
      }
    }
    // Each console line carries its own copy action (the legacy terminal's
    // per-line copy icon); the row's hover-revealed ⧉ button calls it.
    consoleLines = consoleLines.map(ln => ({ ...ln, copy: (e) => { e.stopPropagation(); this.ctxCopy(ln.text, 'line'); } }));
    const liveTail = consoleLines.length ? consoleLines[consoleLines.length - 1].text : 'No jobs running';

    // Fleet bulk runs from the CLI dispatch server (processes.js poll) count
    // toward the topbar running chip alongside session-dispatched jobs.
    const fleetRunning = (s.bulkOps || []).filter(p => p.running);

    const palResults = this.filteredPal(s.palQuery).map((r, i) => ({ ...r,
      bg: i === s.palIdx ? 'var(--panel-2)' : 'transparent', run: () => this.runPal(r) }));

    const stub = ['', '', 'home'];

    return {
      userName, userInitials: userName.slice(0, 2).toUpperCase(),
      userAvatar: (window.CC_BOOT && window.CC_BOOT.userAvatar) || '',
      userHasAvatar: !!(window.CC_BOOT && window.CC_BOOT.userAvatar),
      userNoAvatar: !(window.CC_BOOT && window.CC_BOOT.userAvatar),
      greeting: `Good ${dayPart}, ${userName}`,
      statsLine: this._hydrated ? this.realStats() : booted ? '' : (isOp ? '128 sites · 94 domains · fleet coverage 87%' : '4 sites · 6 domains · everything backed up'),
      homeSkel, statsSkel: homeSkel,
      fleetGlance: this._hydrated ? this.realFleetGlance() : [],
      fgShow: this._hydrated && this.realFleetGlance().length > 0,
      nav: primary, navOperate: operate.map(n => n), navBottom: isOp ? [this.navItem('users', 'Users', 'accounts'), this.navItem('settings', 'Settings')] : [this.navItem('settings', 'Settings')],
      screenTitle: ({ home: 'Home', chat: 'Chat', support: 'Support', relay: 'AI Relay', relayProject: 'AI Relay', sites: 'Sites', site: 'Sites', domains: 'Domains', domain: 'Domains', accounts: 'Accounts', account: 'Accounts', billing: 'Billing', invoice: 'Billing', security: 'Security', audits: 'Site Audits', activity: 'Activity', reports: 'Reports', users: 'Users', archives: 'Archives', servers: 'Servers', server: 'Servers', settings: 'Settings', profile: 'Profile', status: 'Status page' })[s.route] || stub[0],
      userRole: isOp ? 'Operator' : 'Customer',
      showMinnAdmin: !!(window.CC_BOOT && window.CC_BOOT.minnAdminUrl),
      minnAdminUrl: (window.CC_BOOT && window.CC_BOOT.minnAdminUrl) || '#',
      homeLink: (window.CC_BOOT && window.CC_BOOT.homeLink) || '/',
      logoutUrl: (window.CC_BOOT && window.CC_BOOT.logoutUrl) || '#',
      // Logging out stops this device's chat notifications first (chat.js).
      logoutGo: e => {
        e.stopPropagation();
        if (!this._chat || !this._chat.push || !this._chat.push.sub) return;
        e.preventDefault();
        const href = e.currentTarget.href;
        this.chatPushOff().then(() => { location.href = href; });
      },
      showSwitchBack: !!(window.CC_BOOT && window.CC_BOOT.switchBackUrl),
      switchBackUrl: (window.CC_BOOT && window.CC_BOOT.switchBackUrl) || '#',
      switchBackLabel: (window.CC_BOOT && window.CC_BOOT.switchBackLabel) || 'Switch back',
      dockBtnTitle: 'Terminal · ⌃`',
      dockBtnIcon: 'M4 17l6-6-6-6M12 19h8',
      runningLabel: (() => {
        const jc = jobs.filter(j => j.running).length;
        // A lone fleet bulk run reads as its live progress ("update · 47.1%").
        if (jc === 0 && fleetRunning.length === 1) return fleetRunning[0].command + ' · ' + fleetRunning[0].percent + '%';
        const c = jc + fleetRunning.length;
        return c === 1 ? '1 job running' : c + ' jobs running';
      })(),
      showOperate: isOp && variant !== 'topnav',
      showRail: variant !== 'topnav' && !s.navHidden, showTopNav: variant === 'topnav',
      // Collapse is animated, not unmounted (see the .cc-rail note in app.html).
      navW: s.navHidden ? '0px' : '240px',
      navPadX: s.navHidden ? '0px' : '12px',
      navOpacity: s.navHidden ? '0' : '1',
      // Collapsed = inert. Mobile Chromium's compositor still hit-tests the
      // zero-width opacity-0 fixed rail, swallowing taps on the topbar toggle.
      navPE: s.navHidden ? 'none' : 'auto',
      // Scrim behind the mobile drawer (the overlay covers the topbar toggle,
      // so tapping outside is the close affordance). Desktop CSS hides it.
      navBackdrop: s.navHidden ? 'none' : 'block',
      navBorder: s.navHidden ? '0' : '1px solid var(--rule)',
      toggleNav: () => this.toggleNav(),
      railWidth: variant === 'slim' ? '56px' : '208px',
      labelDisplay: variant === 'slim' ? 'none' : 'inline',
      railJustify: variant === 'slim' ? 'center' : 'flex-start',
      // Dock lives bottom-right in the Minn shell so it never overlaps the sidebar user card.
      dockSide: 'right',
      showHome: s.route === 'home', showSites: s.route === 'sites', showSite: s.route === 'site',
      showDomains: s.route === 'domains', showDomain: s.route === 'domain',
      showAccounts: s.route === 'accounts', showAccount: s.route === 'account', showBilling: s.route === 'billing', showInvoice: s.route === 'invoice',
      showSecurity: s.route === 'security', showAudits: s.route === 'audits', showReports: s.route === 'reports', showSupport: (s.route === 'support' && !!supportOn) || (s.route === 'relay' && !isOp && relayOn),
      showArchives: s.route === 'archives', showServers: isOp && s.route === 'servers', showSettings: s.route === 'settings', showProfile: s.route === 'profile',
      showStub: !['home', 'chat', 'support', 'sites', 'site', 'relay', 'relayProject', 'domains', 'domain', 'accounts', 'account', 'billing', 'invoice', 'security', 'audits', 'activity', 'reports', 'archives', 'servers', 'server', 'container', 'settings', 'profile', 'users', 'status'].includes(s.route),
      stubTitle: stub[0], stubDesc: stub[1], stubIcon: this.ICONS[stub[2]],
      launcher, attention, attentionCount: attention.filter(a => !a.clear).length,
      jobs, activity, pinned, pinnedTitle: isOp ? 'Pinned sites' : 'Your sites',
      dockJobs, dockJobsShow: dockSorted.length > 0,
      dockMoreShow: s.dockJobsAll ? dockSorted.length > DOCK_JOB_CAP : dockSorted.length > dockJobs.length,
      dockMoreLabel: s.dockJobsAll ? 'Show fewer' : '+ ' + (dockSorted.length - dockJobs.length) + ' more',
      toggleDockJobs: () => this.setState(st => ({ dockJobsAll: !st.dockJobsAll })),
      ...listVals, ...detailVals, ...domainsVals, ...domainVals,
      ...accountsVals, ...accountVals, ...billingVals,
      ...securityVals, ...auditsVals, ...reportsVals, ...archivesVals, ...serversVals, ...settingsVals, ...profileVals,
      ...this.relayVals(s),
      ...(this.chatVals ? this.chatVals(s) : {}),
      ...(this.chatTriageVals ? this.chatTriageVals(s) : {}),
      ...(isOp && this.statusVals ? this.statusVals(s) : { showStatus: false }),
      ...(this.statusAlertVals ? this.statusAlertVals(s) : {}),
      ...(this.restoreVals ? this.restoreVals(s) : {}),
      ...(this.envAddVals ? this.envAddVals(s) : {}),
      ...(this.envDeployVals ? this.envDeployVals(s) : {}),
      goProfile: this.go('profile'),
      // Inline refs re-fire ref(null) + ref(el) on EVERY render, so "is this a
      // fresh mount" must compare against a slot the null call never clears
      // (_consoleKnown) — comparing against _consoleEl made every re-render
      // look like a mount and re-pinned the user to the bottom mid-scroll.
      consoleRef: (el) => {
        if (el && el !== this._consoleKnown) {
          this._consoleKnown = el;
          this._consolePinned = true;
          el.scrollTop = el.scrollHeight;
          el.addEventListener('scroll', () => {
            this._consolePinned = el.scrollHeight - el.scrollTop - el.clientHeight < 12;
          });
        }
        this._consoleEl = el;
      },
      runningCount: jobs.filter(j => j.running).length + fleetRunning.length,
      hasRunning: jobs.some(j => j.running) || fleetRunning.length > 0,
      dockIdle: !jobs.some(j => j.running) && fleetRunning.length === 0,
      consoleLines, liveTail, consoleBg: 'var(--panel)',
      ...this.computeTermVals(s),
      ...this.computeActivityPage(s),
      ...this.computeUsersPage(s),
      // processes.js loads after app.js — guard per the render-time mixin rule.
      ...(this.computeBulkOps ? this.computeBulkOps(s) : { bulkOps: [], bulkShow: false, bpOpen: false }),
      dockOpen: s.dockOpen, dockClosed: !s.dockOpen,
      // The console is available to everyone. The server scopes /run/code to
      // sites the caller can access (captaincore_verify_permissions per env),
      // so a customer can only ever run against their own sites — the target
      // picker already only lists their FLEET.
      termShow: true,
      paletteOpen: s.paletteOpen, palQuery: s.palQuery, palResults,
      themePref: this.themePref(),
      themeIsSystem: this.themePref() === 'system',
      themeNotSystem: this.themePref() !== 'system',
      themeIcon: this.themePref() === 'light'
        ? 'M12 4V2m0 20v-2M4 12H2m20 0h-2M5.6 5.6 4.2 4.2m15.6 15.6-1.4-1.4m0-12.8 1.4-1.4M4.2 19.8l1.4-1.4M12 7a5 5 0 100 10 5 5 0 000-10z'
        : 'M21 12.8A9 9 0 1111.2 3a7 7 0 009.8 9.8z',
      themeTitle: 'Theme: ' + ({ system: 'System', light: 'Light', dark: 'Dark' }[this.themePref()] || 'System')
        + ' (click to switch light and dark, right-click for options)',
      toggleTheme: () => this.toggleTheme(),
      themeMenu: (e) => this.openThemeMenu(e),
      toasts: this.toastVals(),
      goHome: this.go('home'), goSites: this.go('sites'), goActivity: this.go('activity'),
      // Site detail for an id that is not in the (hydrated) fleet: deleted, or
      // not shared with this user. Renders a not-found panel instead of a
      // borrowed header (see computeDetail).
      siteMissing: s.route === 'site' && !!this._hydrated && !this.FLEET.some(x => x.id === s.siteId),
      // Before hydrate() the fleet is the design-mode sample, so a deep link
      // would wear its numbers and a Kinsta login: show a skeleton instead.
      siteLoading: s.route === 'site' && !this._hydrated,
      siteFound: s.route !== 'site' || (!!this._hydrated && this.FLEET.some(x => x.id === s.siteId)),
      siteMissingId: s.siteId ? '#' + s.siteId : '',
      siteMissingShowArchives: isOp,
      siteMissingArchives: this.go('archives'),
      ctxOpen: !!s.ctxMenu,
      ctxX: s.ctxMenu ? s.ctxMenu.x + 'px' : '0px',
      ctxY: s.ctxMenu ? s.ctxMenu.y + 'px' : '0px',
      ctxEntries: (s.ctxMenu ? s.ctxMenu.entries : []).map(en => ({
        label: en.label, fg: en.danger ? 'var(--bad)' : en.active ? 'var(--brand-ink)' : 'var(--ink)',
        run: () => { this.closeCtxMenu(); en.act(); } })),
      ctxClose: () => this.closeCtxMenu(),
      ctxCloseCtx: (e) => { e.preventDefault(); this.closeCtxMenu(); },
      openDock: () => this.setState({ dockOpen: true }),
      closeDock: () => this.setState({ dockOpen: false }),
      openPalette: () => this.setState({ paletteOpen: true, palQuery: '', palIdx: 0 }),
      // Help & shortcuts — most people never discover ⌘K on their own, so the
      // topbar ? and a palette command both open the same primer.
      helpOpen: !!s.helpOpen,
      helpVersion: (window.CC_BOOT && window.CC_BOOT.version) ? 'v' + window.CC_BOOT.version : '',
      openHelp: () => this.setState({ helpOpen: true, ctxMenu: null }),
      closeHelp: () => this.setState({ helpOpen: false }),
      helpOpenPalette: () => this.setState({ helpOpen: false, paletteOpen: true, palQuery: '', palIdx: 0 }),
      closePalette: () => this.setState({ paletteOpen: false }),
      ddClose: () => this.setState({ ddOpen: '', ddQ: '' }),
      // Focus-on-mount ref for a screen's LEADING search/filter input (Users →
      // "Filter users…", Sites → "Filter sites…", dialog pickers, …). The flag
      // lives on the DOM node (the cookbook-search pattern): re-renders hand
      // back the same node and must not steal focus mid-typing; an sc-if
      // remount — entering the route/tab — makes a fresh node and focuses
      // again. Skipped on phones, where autofocus pops the keyboard over the
      // page. New list screens should put this ref on their toolbar search.
      leadFocusRef: el => { if (el && !el._focused && !this.isMobile()) { el._focused = true; el.focus(); } },
      // The main scroll pane — page changes scroll it back to the top.
      mainRef: el => { this._mainEl = el; },
      ddQ: s.ddQ, onDdQ: e => this.setState({ ddQ: e.target.value }),
      stopProp: (e) => e.stopPropagation(),
      onPalInput: (e) => this.setState({ palQuery: e.target.value, palIdx: 0 }),
      // Generic in-app confirm dialog (toast.js uiConfirm) — guarded, later mixin.
      ...(this.confirmVals ? this.confirmVals(s) : { ucOpen: false, ucParas: [], ucHasBody: false, ucGo: () => {}, closeUc: () => {} })
    };
  }
}
