<?php use MuseDockPanel\View; use MuseDockPanel\Flash; ?>
<?php
    $systemTimeEpochMs = (int) round(microtime(true) * 1000);
    $systemTimezoneName = date_default_timezone_get() ?: 'UTC';
    $systemTimezoneLabel = date('T') ?: 'UTC';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= View::e($pageTitle ?? 'Dashboard') ?> — <?= View::e($panelName) ?></title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        :root { --sidebar-w: 250px; --header-h: 56px; }
        body { background: #0f172a; color: #e2e8f0; font-family: 'Inter', -apple-system, sans-serif; }
        .sidebar { position: fixed; top: 0; left: 0; width: var(--sidebar-w); height: 100vh;
                   background: #1e293b; border-right: 1px solid #334155; z-index: 100; display: flex; flex-direction: column; }
        .sidebar-brand { padding: 1rem 1.25rem; border-bottom: 1px solid #334155; }
        .sidebar-brand h5 { margin: 0; color: #38bdf8; font-weight: 700; font-size: 1.1rem; }
        .sidebar-brand small { color: #64748b; font-size: 0.7rem; }
        .sidebar-nav { padding: 0.75rem 0; flex: 1; }
        .sidebar-nav a { display: flex; align-items: center; gap: 0.75rem; padding: 0.6rem 1.25rem;
                         color: #94a3b8; text-decoration: none; font-size: 0.9rem; transition: all 0.15s; }
        .sidebar-nav a:hover, .sidebar-nav a.active { background: rgba(56,189,248,0.1); color: #38bdf8; }
        .sidebar-nav a i { font-size: 1.1rem; width: 20px; text-align: center; }
        .sidebar-footer { padding: 1rem 1.25rem; border-top: 1px solid #334155; font-size: 0.8rem; }
        .sidebar-footer a { color: #94a3b8; text-decoration: none; }
        .sidebar-footer a:hover { color: #f87171; }
        .sidebar-logout-btn { background: none; border: 0; padding: 0; color: #94a3b8; font-size: inherit; line-height: inherit; cursor: pointer; }
        .sidebar-logout-btn:hover { color: #f87171; }
        .main-content { margin-left: var(--sidebar-w); min-height: 100vh; }
        .top-bar { padding: 1rem 2rem; border-bottom: 1px solid #1e293b; display: flex;
                   justify-content: space-between; align-items: center; gap: 1rem; background: #0f172a; }
        .top-bar h4 { margin: 0; font-size: 1.2rem; font-weight: 600; }
        .top-bar-right { margin-left: auto; display: flex; align-items: center; justify-content: flex-end; gap: 0.75rem; }
        .system-time-clock { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        @media (max-width: 768px) {
            .top-bar { flex-wrap: wrap; }
            .top-bar-right { width: 100%; flex-wrap: wrap; justify-content: flex-end; }
        }
        .content-area { padding: 1.5rem 2rem; }
        .card { background: #1e293b; border: 1px solid #334155; border-radius: 12px; }
        .card-header { background: transparent; border-bottom: 1px solid #334155; padding: 1rem 1.25rem; font-weight: 600; }
        .table { color: #e2e8f0; --bs-table-bg: transparent; --bs-table-striped-bg: rgba(255,255,255,0.02); --bs-table-hover-bg: rgba(56,189,248,0.05); }
        .table thead th { border-bottom: 1px solid #334155; color: #94a3b8; font-weight: 500; font-size: 0.85rem; text-transform: uppercase; background: transparent; }
        .table td { border-bottom: 1px solid rgba(51,65,85,0.5); vertical-align: middle; background: transparent; }
        .table-hover tbody tr:hover { --bs-table-hover-bg: rgba(56,189,248,0.05); }
        .table-sm td, .table-sm th { background: transparent; }
        .stat-card { background: #1e293b; border: 1px solid #334155; border-radius: 12px; padding: 1.25rem; }
        .stat-card .stat-value { font-size: 1.75rem; font-weight: 700; color: #f1f5f9; }
        .stat-card .stat-label { color: #64748b; font-size: 0.85rem; margin-top: 0.25rem; }
        .stat-card .stat-icon { font-size: 2rem; color: #334155; }
        .badge-active { background: rgba(34,197,94,0.15); color: #22c55e; }
        .badge-suspended { background: rgba(239,68,68,0.15); color: #ef4444; }
        .progress { background: #334155; height: 8px; border-radius: 4px; }
        .form-control, .form-select { background: #0f172a; border: 1px solid #334155; color: #e2e8f0; }
        .form-control:focus, .form-select:focus { background: #0f172a; border-color: #38bdf8; color: #e2e8f0; box-shadow: 0 0 0 2px rgba(56,189,248,0.2); }
        .form-control:-webkit-autofill,
        .form-control:-webkit-autofill:hover,
        .form-control:-webkit-autofill:focus,
        .form-select:-webkit-autofill,
        .form-select:-webkit-autofill:hover,
        .form-select:-webkit-autofill:focus {
            -webkit-text-fill-color: #f1f5f9 !important;
            caret-color: #f1f5f9 !important;
            box-shadow: 0 0 0 1000px #0f172a inset !important;
            transition: background-color 9999s ease-in-out 0s;
            border-color: #38bdf8;
        }
        .btn-primary { background: #0ea5e9; border-color: #0ea5e9; }
        .btn-primary:hover { background: #0284c7; border-color: #0284c7; }
        .btn-outline-light { border-color: #334155; color: #94a3b8; }
        .btn-outline-light:hover { background: rgba(56,189,248,0.1); border-color: #38bdf8; color: #38bdf8; }
        .form-label { color: #94a3b8; font-size: 0.85rem; font-weight: 500; }
        .form-text { color: #94a3b8 !important; }
        label { color: #e2e8f0; }
        .card-header { color: #e2e8f0; }
        .card-body { color: #e2e8f0; }
        h1, h2, h3, h4, h5, h6 { color: #f1f5f9; }
        p, span, div, td, th, li, a { color: inherit; }
        .text-muted { color: #64748b !important; }
        small { color: #94a3b8; }
        /* Cabeceras y avisos de color sólido (amarillo, rojo, verde…): el texto secundario y los botones del tema oscuro
           (gris sobre fondo oscuro) se perdían sobre el color. Amarillo/cian: texto oscuro; rojo/verde/azul: blanco. */
        .bg-warning small, .bg-warning .text-muted, .bg-info small, .bg-info .text-muted { color: rgba(0,0,0,.72) !important; }
        .bg-danger small, .bg-danger .text-muted, .bg-success small, .bg-success .text-muted,
        .bg-primary small, .bg-primary .text-muted { color: rgba(255,255,255,.9) !important; }
        .bg-danger .btn-outline-light, .bg-success .btn-outline-light, .bg-primary .btn-outline-light { color: #fff; border-color: rgba(255,255,255,.8); }
        .bg-danger .btn-outline-light:hover, .bg-success .btn-outline-light:hover, .bg-primary .btn-outline-light:hover { background: rgba(255,255,255,.2); border-color: #fff; color: #fff; }
        .bg-warning .btn-outline-light, .bg-info .btn-outline-light { color: #1f2937; border-color: rgba(31,41,55,.7); }
        .bg-warning .btn-outline-light:hover, .bg-info .btn-outline-light:hover { background: rgba(0,0,0,.1); border-color: #1f2937; color: #111827; }
        code { color: #38bdf8; }
        .alert { color: #e2e8f0; }
        .alert-danger { background: rgba(127,29,29,0.34) !important; border-color: rgba(248,113,113,0.35) !important; color: #fecaca !important; }
        .alert-warning { background: rgba(120,53,15,0.34) !important; border-color: rgba(251,191,36,0.35) !important; color: #fde68a !important; }
        .alert-success { background: rgba(20,83,45,0.34) !important; border-color: rgba(34,197,94,0.35) !important; color: #bbf7d0 !important; }
        .alert-info { background: rgba(12,74,110,0.34) !important; border-color: rgba(56,189,248,0.35) !important; color: #bae6fd !important; }
        /* Los demás tipos de Bootstrap salían con fondo claro y letra clara (cuadro blanco sin texto visible en «Bloqueos Cloudflare») */
        .alert-secondary { background: rgba(148,163,184,0.14) !important; border-color: rgba(148,163,184,0.35) !important; color: #cbd5e1 !important; }
        .alert-primary { background: rgba(30,64,175,0.30) !important; border-color: rgba(96,165,250,0.35) !important; color: #bfdbfe !important; }
        .alert-light { background: rgba(226,232,240,0.10) !important; border-color: rgba(226,232,240,0.30) !important; color: #e2e8f0 !important; }
        .alert-dark { background: rgba(2,6,23,0.55) !important; border-color: rgba(100,116,139,0.40) !important; color: #cbd5e1 !important; }
        .form-control::placeholder { color: #475569; }
        option { background: #1e293b; color: #e2e8f0; }
        .card-body { background: transparent; }
        .table > :not(caption) > * > * { background: transparent; color: #e2e8f0; }
        .badge.bg-dark { background: #334155 !important; }
        .badge.bg-info { background: rgba(56,189,248,0.15) !important; color: #38bdf8 !important; }
        /* Etiquetas rectangulares con esquinas casi rectas (también las que llevan rounded-pill) y colores del tema.
           Las «subtle» de Bootstrap 5.3 son claras por defecto: salían como píldora blanca con letra verde en el tema oscuro. */
        .badge, .badge.rounded-pill { border-radius: 3px !important; }
        .badge.bg-success-subtle { background: rgba(34,197,94,.14) !important; color: #4ade80 !important; border-color: rgba(34,197,94,.35) !important; }
        .badge.bg-warning-subtle { background: rgba(245,158,11,.14) !important; color: #fbbf24 !important; border-color: rgba(245,158,11,.35) !important; }
        .badge.bg-danger-subtle { background: rgba(239,68,68,.14) !important; color: #f87171 !important; border-color: rgba(239,68,68,.35) !important; }
        .badge.bg-info-subtle { background: rgba(56,189,248,.14) !important; color: #38bdf8 !important; border-color: rgba(56,189,248,.35) !important; }
        .badge.bg-primary-subtle { background: rgba(96,165,250,.14) !important; color: #60a5fa !important; border-color: rgba(96,165,250,.35) !important; }
        .badge.bg-secondary-subtle { background: rgba(148,163,184,.14) !important; color: #94a3b8 !important; border-color: rgba(148,163,184,.3) !important; }
        .btn-outline-warning { border-color: #fbbf24; color: #fbbf24; }
        .btn-outline-warning:hover { background: rgba(251,191,36,0.15); color: #fbbf24; }
        .btn-outline-success { border-color: #22c55e; color: #22c55e; }
        .btn-outline-success:hover { background: rgba(34,197,94,0.15); color: #22c55e; }
        .btn-outline-danger, .btn-danger { border-color: #ef4444; }
        .input-group .btn { border-color: #334155; }
        .form-control:disabled, .form-select:disabled { background: #334155; color: #f1f5f9; opacity: 1; -webkit-text-fill-color: #f1f5f9; border-color: #475569; }
        .swal2-popup { border-radius: 16px; }
        .swal2-popup .swal2-title { color: #f8fafc; }
        .swal2-popup .swal2-html-container { color: #f8fafc; }
        .swal2-popup .swal2-html-container .text-muted { color: #e5e7eb !important; }
        .swal2-popup.swal-dark-popup { border: 1px solid #334155; background: #1e293b !important; color: #f8fafc !important; }
        .swal2-popup.swal-dark-popup .swal2-title { color: #f8fafc !important; }
        .swal2-popup.swal-dark-popup .swal2-html-container { color: #f8fafc !important; }
        .swal2-popup.swal-dark-popup .swal2-html-container .text-muted { color: #e5e7eb !important; }
        .swal2-popup.swal-dark-popup .swal2-html-container p,
        .swal2-popup.swal-dark-popup .swal2-html-container div,
        .swal2-popup.swal-dark-popup .swal2-html-container li,
        .swal2-popup.swal-dark-popup .swal2-html-container span { color: inherit; }
        .swal2-popup.swal-dark-popup .swal2-input,
        .swal2-popup.swal-dark-popup .swal2-textarea,
        .swal2-popup.swal-dark-popup .swal2-select { background: #0f172a !important; border-color: #334155 !important; color: #f8fafc !important; }
        .swal2-popup .swal2-cancel { background: #334155 !important; color: #94a3b8 !important; border: 1px solid #475569 !important; }
        pre.musedock-copy-block { position: relative; padding-top: 2.2rem; }
        pre.musedock-copy-block .musedock-copy-btn {
            position: absolute;
            top: 0.5rem;
            right: 0.5rem;
            border: 1px solid #475569;
            background: #0f172a;
            color: #f8fafc;
            border-radius: 8px;
            font-size: 0.75rem;
            line-height: 1;
            padding: 0.35rem 0.55rem;
            cursor: pointer;
        }
        pre.musedock-copy-block .musedock-copy-btn:hover {
            border-color: #38bdf8;
            color: #38bdf8;
            background: #111827;
        }
    </style>
    <script>
    // Auditoría 2026-11-30: escape HTML común para todo dato externo (dominios, registros DNS,
    // nombres de nodos, respuestas de API…) que se meta en innerHTML o en atributos.
    // Escapa también comillas: vale dentro de atributos entre comillas simples o dobles.
    window.panelEsc = function (v) {
        return String(v == null ? '' : v).replace(/[&<>"'`]/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;', '`': '&#96;' }[c];
        });
    };
    </script>
</head>
<body>
<?php // Token CSRF siempre presente: los botones que montan su formulario con JS lo copian de
      // input[name=_csrf_token]; sin otro formulario en la página se enviaban sin token. ?>
<input type="hidden" name="_csrf_token" value="<?= \MuseDockPanel\View::csrfToken() ?>" form="__none" id="globalCsrfToken">

<!-- Sidebar -->
<div class="sidebar">
    <div class="sidebar-brand">
        <h5><i class="bi bi-hdd-rack"></i> MuseDock Panel</h5>
        <?php if (!empty($panelHostname)): ?>
            <div><small style="color:#94a3b8;font-size:0.75rem;"><i class="bi bi-server" style="font-size:0.65rem;"></i> <?= View::e($panelHostname) ?></small></div>
        <?php endif; ?>
        <a href="/changelog" style="text-decoration:none;"><small style="color:#64748b;">v<?= View::e($panelVersion) ?></small></a>
    </div>
    <nav class="sidebar-nav">
        <a href="/" class="<?= ($pageTitle ?? '') === 'Dashboard' ? 'active' : '' ?>">
            <i class="bi bi-speedometer2"></i> Dashboard
        </a>
        <a href="/monitor" class="<?= ($pageTitle ?? '') === 'Monitoring' ? 'active' : '' ?>">
            <i class="bi bi-activity"></i> Monitoring
        </a>
        <a href="/accounts" class="<?= str_contains($pageTitle ?? '', 'Hosting') || str_contains($pageTitle ?? '', 'Create') ? 'active' : '' ?>">
            <i class="bi bi-server"></i> Hosting Accounts
        </a>
        <a href="/domains" class="<?= str_contains($pageTitle ?? '', 'Domain') ? 'active' : '' ?>">
            <i class="bi bi-globe2"></i> Domains
        </a>
        <a href="/databases" class="<?= str_contains($pageTitle ?? '', 'Base') || str_contains($pageTitle ?? '', 'Crear Base') ? 'active' : '' ?>">
            <i class="bi bi-database"></i> Databases
        </a>
        <a href="/customers" class="<?= str_contains($pageTitle ?? '', 'Customer') ? 'active' : '' ?>">
            <i class="bi bi-people"></i> Customers
        </a>
        <a href="/mail?tab=general" class="<?= str_contains($pageTitle ?? '', 'Mail') ? 'active' : '' ?>">
            <i class="bi bi-envelope"></i> Mail
        </a>
        <a href="/system-users" class="<?= str_contains($pageTitle ?? '', 'System User') ? 'active' : '' ?>">
            <i class="bi bi-people-fill"></i> System Users
        </a>
        <a href="/logs" class="<?= ($pageTitle ?? '') === 'Activity Log' ? 'active' : '' ?>">
            <i class="bi bi-journal-text"></i> Activity Log
        </a>
        <a href="/admin/file-audit-log" class="<?= str_contains($pageTitle ?? '', 'File Audit') ? 'active' : '' ?>">
            <i class="bi bi-shield-check"></i> File Audit Log
        </a>
        <a href="/backups" class="<?= str_contains($pageTitle ?? '', 'Backup') ? 'active' : '' ?>">
            <i class="bi bi-cloud-arrow-down"></i> Backups
        </a>
        <a href="/settings/server" class="<?= str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/settings') ? 'active' : '' ?>">
            <i class="bi bi-gear"></i> Settings
        </a>
    </nav>
    <div class="sidebar-footer">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <a href="/docs" style="text-decoration:none;color:#94a3b8;" title="Documentacion">
                <i class="bi bi-journal-text"></i> Docs
            </a>
            <a href="/changelog" style="text-decoration:none;color:#64748b;" title="Changelog">v<?= View::e($panelVersion) ?></a>
        </div>
        <a href="/profile" style="text-decoration:none;color:#94a3b8;" title="Mi Perfil"><i class="bi bi-person-circle"></i> <?= View::e($currentUser['username'] ?? 'admin') ?></a>
        <?php /* Auditoría 2026-11-30: cerrar sesión por POST con CSRF (antes un enlace GET). */ ?>
        <form method="POST" action="/logout" class="float-end d-inline m-0 p-0">
            <?= View::csrf() ?>
            <button type="submit" class="sidebar-logout-btn" title="Cerrar sesion" aria-label="Cerrar sesion"><i class="bi bi-box-arrow-right"></i></button>
        </form>
    </div>
</div>

<!-- Main content -->
<div class="main-content">
    <div class="top-bar">
        <h4 class="d-flex align-items-center gap-2 mb-0">
            <a href="#" id="nav-back" class="btn btn-sm btn-outline-secondary d-none" title="Volver" aria-label="Volver"><i class="bi bi-arrow-left"></i></a>
            <span><?= View::e($pageTitle ?? 'Dashboard') ?></span>
        </h4>
        <div class="top-bar-right">
            <span
                id="system-time-clock"
                class="text-muted small system-time-clock"
                data-server-epoch-ms="<?= $systemTimeEpochMs ?>"
                data-server-timezone="<?= View::e($systemTimezoneName) ?>"
                data-server-timezone-label="<?= View::e($systemTimezoneLabel) ?>"
            ><?= date('l, d M Y, H:i:s') ?> (<?= View::e($systemTimezoneLabel) ?> — System Time)</span>
            <span id="update-banner" style="display:none;">
                <a href="/settings/updates" class="badge text-decoration-none" style="background:rgba(34,197,94,0.15);color:#22c55e;font-size:0.8rem;padding:6px 12px;">
                    <i class="bi bi-cloud-arrow-down me-1"></i>
                    v<span id="update-remote-ver"></span> disponible
                </a>
            </span>
        </div>
    </div>

    <div class="content-area">
        <?php if (\MuseDockPanel\Settings::get('cluster_fenced', '0') === '1' || is_file(\MuseDockPanel\Services\FailoverSafetyService::FENCE_FLAG)): ?>
        <?php /* Servidor apartado (fence): que se vea en todas las páginas, no solo en Cluster. */ ?>
        <div class="alert mb-3" role="alert" style="background:rgba(239,68,68,.15);border:1px solid rgba(239,68,68,.5);color:#fca5a5;">
            <i class="bi bi-sign-stop-fill me-2"></i><strong>Servidor APARTADO (fenced)</strong> desde
            <?= \MuseDockPanel\View::e(\MuseDockPanel\Settings::get('cluster_fenced_at', '?')) ?>:
            no sirve webs (Caddy parado), sus bases de datos de clientes están en solo lectura y no copia ficheros.
            Otro nodo hace de principal. Estás en el <strong>panel de rescate</strong>.
            <span class="d-block small mt-1 text-muted">Motivo: <?= \MuseDockPanel\View::e(\MuseDockPanel\Settings::get('cluster_fenced_reason', '—')) ?>
            · Para reactivarlo o convertirlo en copia del principal: <code>bin/cluster-switch.php</code> (unfence / demote / promote).</span>
            <?php $__rj = \MuseDockPanel\Services\FailoverSafetyService::rejoinPending(); ?>
            <?php if ($__rj): ?>
            <?php $__run = (int)\MuseDockPanel\Settings::get('cluster_rejoin_running_at', '0'); $__busy = $__run > 0 && time() - $__run < 3600; ?>
            <div class="mt-2 pt-2" style="border-top:1px solid rgba(239,68,68,.35);">
                <strong>No se ha reincorporado solo como copia de <?= \MuseDockPanel\View::e((string)$__rj['name']) ?>.</strong>
                <span class="small d-block mt-1" style="color:#fecaca;">Motivo: <?= \MuseDockPanel\View::e((string)$__rj['reason']) ?></span>
                <?php if ($__busy): ?>
                    <span class="small d-block mt-2"><i class="bi bi-hourglass-split me-1"></i>Reincorporación en curso desde hace <?= (int)round((time() - $__run) / 60) ?> min (storage/logs/rejoin.log). Recarga en unos minutos.</span>
                <?php else: ?>
                <form method="POST" action="/cluster/rejoin" class="mt-2 d-inline" onsubmit="return confirm('Este servidor se convertirá en copia de <?= \MuseDockPanel\View::e(addslashes((string)$__rj['name'])) ?> y puede descartar lo escrito aquí desde el relevo si no coincide con el nuevo master. Tarda unos minutos y no corta el sitio. ¿Seguir?')">
                    <?= \MuseDockPanel\View::csrf() ?>
                    <button type="submit" class="btn btn-sm btn-danger"><i class="bi bi-arrow-repeat me-1"></i>Reincorporar como copia de <?= \MuseDockPanel\View::e((string)$__rj['name']) ?></button>
                </form>
                <span class="small ms-2" style="color:#fecaca;">El panel lo reintenta solo cada 5 minutos.</span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php include dirname(__DIR__) . '/partials/flash-toasts.php'; ?>

        <?= $content ?>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
const musedockSwalDefaults = {
    background: '#1e293b',
    color: '#f8fafc',
    confirmButtonColor: '#0ea5e9',
    cancelButtonColor: '#475569',
    customClass: { popup: 'swal-dark-popup' }
};

function musedockNormalizeSwalArgs(args) {
    const first = args[0];
    if (first && typeof first === 'object' && !Array.isArray(first)) {
        return Object.assign({}, first);
    }
    if (typeof first === 'string') {
        return {
            title: first,
            text: args.length > 1 ? args[1] : undefined,
            icon: args.length > 2 ? args[2] : undefined
        };
    }
    return {};
}

function musedockApplySwalDefaults(payload) {
    const source = payload && typeof payload === 'object' ? payload : {};
    const userDidOpen = typeof source.didOpen === 'function' ? source.didOpen : null;
    const customClass = source.customClass && typeof source.customClass === 'object' ? source.customClass : {};
    const themed = Object.assign({}, musedockSwalDefaults, source);
    themed.background = musedockSwalDefaults.background;
    themed.color = musedockSwalDefaults.color;

    return Object.assign({}, themed, {
        customClass: Object.assign({}, musedockSwalDefaults.customClass, customClass, {
            popup: [musedockSwalDefaults.customClass.popup, customClass.popup]
                .filter(Boolean)
                .filter((value, index, all) => all.indexOf(value) === index)
                .join(' ')
        }),
        didOpen: function(popup) {
            const title = popup.querySelector('.swal2-title');
            const html = popup.querySelector('.swal2-html-container');
            if (title) title.style.setProperty('color', '#f8fafc', 'important');
            if (html) {
                html.style.setProperty('color', '#f8fafc', 'important');
                html.style.setProperty('opacity', '1', 'important');
            }
            popup.querySelectorAll('.text-muted, small').forEach(function(el) {
                el.style.setProperty('color', '#e5e7eb', 'important');
            });
            popup.querySelectorAll('code').forEach(function(el) {
                el.style.setProperty('color', '#93c5fd', 'important');
            });
            if (userDidOpen) userDidOpen(popup);
        }
    });
}

if (window.Swal && typeof window.Swal.mixin === 'function') {
    window.SwalDark = window.Swal.mixin(musedockSwalDefaults);
}

if (window.Swal && typeof window.Swal.fire === 'function') {
    const musedockSwalBaseFire = window.Swal.fire.bind(window.Swal);
    window.Swal.fire = function(...args) {
        return musedockSwalBaseFire(musedockApplySwalDefaults(musedockNormalizeSwalArgs(args)));
    };
}

if (window.SwalDark && typeof window.SwalDark.fire === 'function') {
    const musedockSwalDarkBaseFire = window.SwalDark.fire.bind(window.SwalDark);
    window.SwalDark.fire = function(...args) {
        return musedockSwalDarkBaseFire(musedockApplySwalDefaults(musedockNormalizeSwalArgs(args)));
    };
}

window.MuseModal = {
    fire: function(options) {
        if (window.Swal && typeof window.Swal.fire === 'function') return window.Swal.fire(options || {});
        return Promise.resolve({ isConfirmed: true });
    },
    confirm: function(options) {
        const opts = Object.assign({
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Confirmar',
            cancelButtonText: 'Cancelar'
        }, options || {});
        return this.fire(opts);
    },
    toast: function(options) {
        const opts = Object.assign({
            toast: true,
            position: 'top-end',
            showConfirmButton: false,
            timer: 2200,
            timerProgressBar: true
        }, options || {});
        return this.fire(opts);
    }
};

// Confirm action helper
function confirmAction(form, options, preSubmitFn) {
    window.MuseModal.confirm({
        title: options.title || 'Are you sure?',
        text: options.text || '',
        icon: options.icon || 'warning',
        html: options.html || undefined,
        confirmButtonText: options.confirmText || 'Confirm',
        cancelButtonText: options.cancelText || 'Cancel',
    }).then(function(result) {
        if (result.isConfirmed) {
            if (typeof preSubmitFn === 'function') preSubmitFn();
            form.submit();
        }
    });
}

// Los mensajes Flash se muestran como toasts (partials/flash-toasts.php).

function musedockParseLegacyConfirmText(handler) {
    const match = String(handler || '').trim().match(/^return\s+confirm\(([\s\S]+)\)\s*;?\s*$/i);
    if (!match) return null;
    const arg = match[1].trim();
    if ((arg.startsWith("'") && arg.endsWith("'")) || (arg.startsWith('"') && arg.endsWith('"'))) {
        const quote = arg[0];
        const unwrapped = arg.slice(1, -1);
        return unwrapped
            .replace(/\\\\/g, '\\')
            .replace(quote === "'" ? /\\'/g : /\\"/g, quote);
    }
    return arg;
}

function musedockUpgradeLegacyConfirmForms(root) {
    const scope = root && root.querySelectorAll ? root : document;
    scope.querySelectorAll('form[onsubmit]').forEach(function(form) {
        if (form.dataset.musedockConfirmUpgraded === '1') return;
        const handler = form.getAttribute('onsubmit') || '';
        const msg = musedockParseLegacyConfirmText(handler);
        if (!msg) return;

        form.dataset.musedockConfirmUpgraded = '1';
        form.removeAttribute('onsubmit');
        form.addEventListener('submit', function(e) {
            if (form.dataset.musedockSubmitting === '1') {
                form.dataset.musedockSubmitting = '0';
                return;
            }
            e.preventDefault();
            window.MuseModal.confirm({
                title: 'Confirmar accion',
                text: msg,
                icon: 'warning',
                confirmButtonText: 'Continuar',
                cancelButtonText: 'Cancelar'
            }).then(function(result) {
                if (!result.isConfirmed) return;
                form.dataset.musedockSubmitting = '1';
                form.submit();
            });
        });
    });
}

async function musedockCopyText(text) {
    const value = String(text || '');
    if (!value) return false;
    try {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            await navigator.clipboard.writeText(value);
            return true;
        }
    } catch (_) {}

    try {
        const ta = document.createElement('textarea');
        ta.value = value;
        ta.setAttribute('readonly', 'readonly');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.focus();
        ta.select();
        const ok = document.execCommand('copy');
        document.body.removeChild(ta);
        return !!ok;
    } catch (_) {
        return false;
    }
}

function musedockGetPreCopyText(pre) {
    const code = pre.querySelector('code');
    if (code) return code.innerText || code.textContent || '';
    const clone = pre.cloneNode(true);
    clone.querySelectorAll('.musedock-copy-btn').forEach(function(btn) { btn.remove(); });
    return clone.innerText || clone.textContent || '';
}

function musedockEnhanceCopyBlock(pre) {
    if (!pre || pre.dataset.copyEnhanced === '1') return;
    if (pre.classList.contains('no-copy') || pre.dataset.noCopy === 'true') return;
    if (!musedockGetPreCopyText(pre).trim()) return;

    pre.dataset.copyEnhanced = '1';
    pre.classList.add('musedock-copy-block');

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'musedock-copy-btn';
    btn.textContent = 'Copiar';
    btn.addEventListener('click', async function(ev) {
        ev.preventDefault();
        ev.stopPropagation();
        const original = btn.textContent;
        const ok = await musedockCopyText(musedockGetPreCopyText(pre));
        btn.textContent = ok ? 'Copiado' : 'Error';
        setTimeout(function() {
            btn.textContent = original;
        }, 1400);
    });
    pre.appendChild(btn);
}

function musedockInitCopyButtons(root) {
    const scope = root && root.querySelectorAll ? root : document;
    scope.querySelectorAll('pre').forEach(musedockEnhanceCopyBlock);
}

musedockUpgradeLegacyConfirmForms(document);
musedockInitCopyButtons(document);

const musedockUiObserver = new MutationObserver(function(mutations) {
    mutations.forEach(function(mutation) {
        mutation.addedNodes.forEach(function(node) {
            if (!node || node.nodeType !== 1) return;
            if (node.matches && node.matches('pre')) musedockEnhanceCopyBlock(node);
            musedockInitCopyButtons(node);
            musedockUpgradeLegacyConfirmForms(node);
        });
    });
});
musedockUiObserver.observe(document.body, { childList: true, subtree: true });

// Live system clock in header (server-synced, no page reload required)
(function () {
    var clockEl = document.getElementById('system-time-clock');
    if (!clockEl) return;

    var baseEpochMs = Number(clockEl.dataset.serverEpochMs || Date.now());
    var serverTimezone = clockEl.dataset.serverTimezone || 'UTC';
    var serverTimezoneLabel = clockEl.dataset.serverTimezoneLabel || 'UTC';
    var startPerfMs = (typeof performance !== 'undefined' && performance.now) ? performance.now() : Date.now();

    var formatter = new Intl.DateTimeFormat('es-ES', {
        timeZone: serverTimezone,
        weekday: 'long',
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hour12: false
    });

    function renderClock() {
        var currentPerfMs = (typeof performance !== 'undefined' && performance.now) ? performance.now() : Date.now();
        var elapsedMs = currentPerfMs - startPerfMs;
        var now = new Date(baseEpochMs + elapsedMs);
        var formatted = formatter.format(now);
        if (formatted.length > 0) {
            formatted = formatted.charAt(0).toUpperCase() + formatted.slice(1);
        }
        clockEl.textContent = formatted + ' (' + serverTimezoneLabel + ' — System Time)';
    }

    renderClock();
    var clockInterval = setInterval(renderClock, 1000);
    window.addEventListener('beforeunload', function () {
        clearInterval(clockInterval);
    }, { once: true });
})();
</script>
<script>
fetch('/settings/updates/api/status').then(r=>r.json()).then(d=>{
    if(d.has_update){
        document.getElementById('update-remote-ver').textContent=d.remote;
        document.getElementById('update-banner').style.display='inline';
    }
}).catch(()=>{});
</script>
<script>
// Ventana con el detalle por carpeta de un buzón (correos y sin leer), p. ej. para ver si
// hay correo bueno en el spam. Botones con data-mail-folders='[{name,messages,unread,kind}]'.
document.addEventListener('click', function (e) {
    const b = e.target.closest('[data-mail-folders]');
    if (!b || typeof Swal === 'undefined') return;
    e.preventDefault();
    let f = [];
    try { f = JSON.parse(b.dataset.mailFolders || '[]'); } catch (x) { f = []; }
    const esc = (t) => { const d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; };
    const label = (x) => x.kind === 'spam' ? ' <span class="badge bg-warning text-dark">spam</span>' : (x.kind === 'trash' ? ' <span class="badge bg-secondary">papelera</span>' : '');
    f.sort((a, b) => (b.unread - a.unread) || (b.messages - a.messages));
    const rows = f.length ? f.map(x => '<tr' + (x.kind === 'spam' && x.unread > 0 ? ' class="table-warning text-dark"' : '') + '><td>' + esc(x.name) + label(x) + '</td><td class="text-end">' + esc(x.messages)
        + '</td><td class="text-end">' + (x.unread > 0 ? '<strong>' + esc(x.unread) + '</strong>' : '0') + '</td></tr>').join('')
        : '<tr><td colspan="3" class="text-muted">Sin correos.</td></tr>';
    const spamUnread = f.filter(x => x.kind === 'spam').reduce((a, x) => a + x.unread, 0);
    Swal.fire({
        title: esc(b.dataset.mailbox || 'Carpetas'),
        html: '<table class="table table-dark table-sm small text-start mb-2"><thead><tr class="text-muted"><th>Carpeta</th><th class="text-end">Correos</th><th class="text-end">Sin leer</th></tr></thead><tbody>' + rows + '</tbody></table>'
            + (spamUnread > 0 ? '<div class="small text-warning text-start"><i class="bi bi-exclamation-triangle me-1"></i>Hay ' + spamUnread + ' sin leer en el spam: revísalos por si alguno es bueno.</div>' : '')
            + '<div class="small text-muted text-start mt-1">Solo cifras; el contenido se ve en el webmail.</div>',
        width: 560, showCloseButton: true, confirmButtonText: 'Cerrar'
    });
});

// Volver a donde estabas: el panel recuerda, en esta pestaña del navegador, las páginas por
// las que has pasado con su pestaña interna (?tab=…, #…). Los enlaces de "volver" de cada
// página (los de la flecha) llevan a la última vez que estuviste en esa página, con su
// pestaña; y si una página no tiene, aparece una flecha junto al título.
(function () {
    const K = 'md_nav';
    const cur = () => location.pathname + location.search + location.hash;
    let st = [];
    try { st = JSON.parse(sessionStorage.getItem(K) || '[]'); if (!Array.isArray(st)) st = []; } catch (e) { st = []; }
    const save = () => { try { sessionStorage.setItem(K, JSON.stringify(st.slice(-60))); } catch (e) {} };
    const pathOf = (u) => { try { return new URL(u, location.origin).pathname; } catch (e) { return ''; } };
    const here = cur();
    if (st.length && pathOf(st[st.length - 1]) === location.pathname) {
        st[st.length - 1] = here;                         // recarga o cambio de pestaña interna
    } else if (st.length > 1 && pathOf(st[st.length - 2]) === location.pathname) {
        st.pop(); st[st.length - 1] = here;               // has vuelto a la página anterior
    } else {
        st.push(here);
    }
    save();
    // Las pestañas internas cambian la dirección sin recargar: apuntar la del momento.
    const touch = () => { if (st.length) { st[st.length - 1] = cur(); save(); } };
    ['replaceState', 'pushState'].forEach((m) => {
        const orig = history[m];
        history[m] = function () { const r = orig.apply(this, arguments); touch(); return r; };
    });
    window.addEventListener('hashchange', touch);
    window.addEventListener('pagehide', touch);
    document.addEventListener('click', (e) => { if (e.target.closest('a[href]')) touch(); }, true);

    // Enlaces de "volver" de la página: a la última visita de esa página, con su pestaña.
    let ownBack = false;
    document.querySelectorAll('.content-area a[href] > i.bi-arrow-left:first-child').forEach((i) => {
        const a = i.parentElement;
        let u;
        try { u = new URL(a.getAttribute('href'), location.origin); } catch (e) { return; }
        if (u.origin !== location.origin || u.pathname === location.pathname) return;
        ownBack = true;
        for (let k = st.length - 2; k >= 0; k--) {
            if (pathOf(st[k]) === u.pathname) { a.setAttribute('href', st[k]); break; }
        }
    });
    // Flecha junto al título si la página no tiene su propio "volver".
    const prev = st.length > 1 ? st[st.length - 2] : null;
    const btn = document.getElementById('nav-back');
    if (btn && prev && !ownBack) {
        btn.setAttribute('href', prev);
        btn.title = 'Volver a ' + prev;
        btn.classList.remove('d-none');
    }
})();
</script>
</body>
</html>
