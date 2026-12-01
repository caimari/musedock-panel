<?php use MuseDockPanel\View; ?>

<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div><h4 class="mb-1">Mail / Dominios</h4><div class="text-muted small">Dominios remitentes y su estado de activacion para envio.</div></div>
    <div class="d-flex gap-2"><a href="/docs/mail-sections" class="btn btn-outline-light btn-sm"><i class="bi bi-arrow-left me-1"></i>Volver al mapa Mail</a><a href="/mail?tab=domains" class="btn btn-outline-info btn-sm"><i class="bi bi-globe me-1"></i>Abrir Dominios</a></div>
</div>

<div class="card mb-4"><div class="card-header"><i class="bi bi-info-circle me-2"></i>Que hace esta seccion</div><div class="card-body"><p class="small text-muted mb-0">Gestiona que dominios estan autorizados para enviar correo en el modo actual. Cada dominio tiene su estado tecnico (pending/active) segun DNS y validaciones del sistema.</p></div></div>

<div class="row g-4">
    <div class="col-lg-6"><div class="card h-100"><div class="card-header"><i class="bi bi-play-circle me-2"></i>Flujo basico</div><div class="card-body"><ol class="small text-muted mb-0"><li>Anadir dominio remitente.</li><li>Publicar DNS recomendados (SPF, DKIM, DMARC, A/PTR cuando toque).</li><li>Pulsar refresh/check para actualizar estado.</li><li>Confirmar cambio a estado activo.</li></ol></div></div></div>
    <div class="col-lg-6"><div class="card h-100"><div class="card-header"><i class="bi bi-check2-square me-2"></i>Validaciones</div><div class="card-body"><ul class="small text-muted mb-0"><li>DKIM del selector esperado publicado.</li><li>SPF incluye IP/host real de salida.</li><li>DMARC presente con politica definida.</li><li>Dominio en estado usable para SMTP.</li></ul></div></div></div>
</div>

<div class="card mt-4"><div class="card-header"><i class="bi bi-files me-2"></i>Buzones, alias y copias: la regla para no liarse</div><div class="card-body small text-muted">
    <ul>
        <li><strong>Buzones</strong> solo donde escribe gente o llega algo técnico: <code>hello@</code> (contacto), <code>webmaster@</code> (recibe el catch-all y lo técnico) y <code>notify@</code> (envíos automáticos). Las cuentas <code>web-…@</code> son el SMTP de las webs: no se tocan.</li>
        <li><strong>Todo lo demás es alias</strong> (info@, legal@, admin@, support@…) apuntando a uno de esos buzones.</li>
        <li><strong>Enviar copia a…</strong> (editar buzón): una o varias direcciones separadas por comas. El correo <strong>se queda en el buzón</strong> y además va a cada copia, también lo que entra por sus alias y por el catch-all del dominio. Por dentro es un alias con el nombre del propio buzón que lo incluye a él: <code>hello@x → hello@x, master@y</code>. Si borras el buzón de esa lista, el buzón deja de quedarse su correo.</li>
        <li>Un buzón que todavía muestre «sistema antiguo» usa la copia de una sola dirección que no copiaba el catch-all: basta con abrirlo y guardar para pasarlo al nuevo.</li>
    </ul>
    <h6 class="text-light">Pasar un buzón a alias</h6>
    <ol class="mb-2">
        <li>Revisar su correo en el webmail (también la papelera) y guardar lo que importe.</li>
        <li>Crear el alias que lo sustituye (p. ej. <code>support@x → hello@x</code>): desde ese momento el correo nuevo ya va al destino.</li>
        <li>Borrar el buzón. Antes, quitar cualquier alias que le entregue correo (o rebotaría).</li>
    </ol>
    <p class="mb-0">Por MCP: <code>mail_mailbox_stats</code> → <code>mail_mailbox_delete</code> (se niega si el buzón tiene correos o si un alias o el catch-all le entrega, salvo confirmación expresa; si tenía copias, su alias pasa a reenviar a ellas) → <code>mail_alias_create</code>. Para cambiar o quitar alias: <code>mail_alias_update</code> y <code>mail_alias_delete</code>, que explican antes qué pasará con el correo. Todo se aplica también en los nodos de correo.</p>
</div></div>

<div class="card mt-4"><div class="card-body"><h5>DNS al crear un dominio</h5><p>El alta manual abre una revisión de MX, SPF, DKIM, DMARC y el hostname de correo. El destino de la web se conserva y los cambios requieren aceptar el modal.</p><a href="/docs/settings/domain-dns">Consultar la guía completa de DNS y certificados</a></div></div>
