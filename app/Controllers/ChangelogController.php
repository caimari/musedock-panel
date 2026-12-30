<?php
namespace MuseDockPanel\Controllers;

use MuseDockPanel\View;

class ChangelogController
{
    public function index(): void
    {
        $versions = $this->getChangelog();

        View::render('changelog/index', [
            'layout' => 'main',
            'pageTitle' => 'Changelog',
            'versions' => $versions,
        ]);
    }

    private function getChangelog(): array
    {
        return [
            [
                'version' => '1.0.430',
                'date' => '2026-12-30',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => ['Tras un relevo, una web escrita en el Caddyfile del master usa el mismo grupo de PHP que en el master, y no el genérico de su hosting.'],
                        'en' => ['After a failover, a site written in the master\'s Caddyfile uses the same PHP pool as on the master, not its hosting\'s generic one.'],
                    ],
                ],
            ],
            [
                'version' => '1.0.429',
                'date' => '2026-12-30',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'El correo usa siempre el certificado que caduca más tarde (antes, el primero que encontraba, aunque estuviera a punto de caducar).',
                            'Una réplica de correo que toma el mando ya no aparece como «instalación local incompleta».',
                        ],
                        'en' => [
                            'Mail always uses the certificate that expires last (it used the first match, even if about to expire).',
                            'A mail replica that takes over is no longer shown as an "incomplete local installation".',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.428',
                'date' => '2026-12-30',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'La copia de ficheros vuelve a encenderse sola tras un relevo cuando el otro servidor regresa.',
                            'Un antiguo master que vuelve sin VPN pregunta también por internet quién manda, cada minuto, y se aparta.',
                            'Solo puede haber una conversión a réplica en curso.',
                            'El WAL que necesita el antiguo master se reserva antes de promover: vuelve sin copia completa.',
                        ],
                        'en' => [
                            'File sync turns itself back on after a failover once the other server returns.',
                            'A former master that returns without VPN also asks over the internet who is in charge, every minute, and steps aside.',
                            'Only one conversion to replica can run at a time.',
                            'The WAL the former master needs is reserved before promoting, so it can return without a full copy.',
                        ],
                    ],
                    'added' => [
                        'es' => ['Aviso si un PostgreSQL se cae y se recupera una y otra vez, o si la copia horaria del panel está incompleta.'],
                        'en' => ['Alert when a PostgreSQL keeps crashing and recovering, or when the hourly panel backup is incomplete.'],
                    ],
                ],
            ],
            [
                'version' => '1.0.426',
                'date' => '2026-12-17',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'es' => ['El informe de seguridad sale cada 7 días (antes, cada noche). En Ajustes → Avisos se elige la frecuencia, de 1 (diario) a 28 días.'],
                        'en' => ['The security report is now sent every 7 days (was nightly). Choose the frequency in Settings → Alerts, from 1 (daily) to 28 days.'],
                    ],
                    'added' => [
                        'es' => ['MCP: consultar y cambiar todos los ajustes de avisos (frecuencia del informe, umbrales, sensibilidad, topes). Cortar todos los avisos sigue exigiendo contraseña en el panel.'],
                        'en' => ['MCP: read and change all alert settings (report frequency, thresholds, sensitivity, caps). Cutting all alerts still needs the password in the panel.'],
                    ],
                ],
            ],
            [
                'version' => '1.0.425',
                'date' => '2026-12-17',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['MCP `panel_update`: actualizar este panel o, desde el master, un nodo. Se niega si hay cambios sin commit. Los nodos se actualizan a mano una vez y desde ahí ya a distancia.'],
                        'en' => ['MCP `panel_update`: update this panel or, from the master, a node. Refuses when there are uncommitted changes. Update nodes by hand once; remotely afterwards.'],
                    ],
                ],
            ],
            [
                'version' => '1.0.424',
                'date' => '2026-12-17',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => ['El relevo automático actúa también si el principal se apaga: basta con que dos testigos externos lo vean caído 3 minutos (deben estar en otro proveedor).'],
                        'en' => ['Automatic failover now works when the primary is powered off: two external witnesses seeing it down for 3 minutes are enough (they must be at another provider).'],
                    ],
                ],
            ],
            [
                'version' => '1.0.423',
                'date' => '2026-12-17',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Ajustes → Avisos: el diálogo de desconectar o reactivar todos los avisos se lee bien (usa el estilo oscuro del resto).'],
                        'en' => ['Settings → Alerts: the disconnect/reconnect-all dialog is readable again (uses the same dark style as the rest).'],
                    ],
                ],
            ],
            [
                'version' => '1.0.422',
                'date' => '2026-12-16',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => ['El puerto 25 (y la entrada por proxy) aceptaba contraseña sin comprobar el remitente: deja de aceptarla. Para enviar, 587/465.'],
                        'en' => ['Port 25 (and the proxied entry) accepted passwords without checking the sender: authentication is now disabled there. Send through 587/465.'],
                    ],
                    'changed' => [
                        'es' => ['Correo enviado con contraseña: lleva Authentication-Results con auth=pass, solo si todos los puertos con contraseña comprueban el remitente. Aplicar como root: bin/mail-auth-results.php (con --dry-run antes).'],
                        'en' => ['Authenticated mail now carries Authentication-Results with auth=pass, only when every authenticated port checks the sender. Apply as root: bin/mail-auth-results.php (--dry-run first).'],
                    ],
                ],
            ],
            [
                'version' => '1.0.418',
                'date' => '2026-12-10',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Cluster → comparación master ↔ nodo (MCP cluster_drift): ahora compara el UID de cada usuario de hosting. Un mismo usuario con UID distinto en el master y en el nodo, o un usuario local del nodo dentro de la banda de hosting (20000-59999) que no existe en el master, se listan como diferencia a arreglar. El inventario (clone-inventory, sección sites) informa de hosting_uids y band_users.',
                        'Nuevo aviso «UID de hostings distintos entre servidores» (uid_drift, Ajustes → Avisos): el master lo comprueba cada ~30 min con cluster-worker y avisa una vez por cada cambio de la lista, y otra cuando vuelven a coincidir. Se puede silenciar como los demás. Hasta que el nodo tenga este panel (1.0.418) no informa de sus UID y solo se ve una nota.',
                        'Dominios (/domains): buscador, columnas ordenables (dominio, estado DNS, cuenta, cliente, estado, fecha) y paginación con opción «Todos»; los alias y subdominios se mueven con su dominio principal.',
                    ],
                    'fixed' => [
                        'Copia de ficheros: lsyncd reenviaba los mismos ficheros cada ~15 s (CPU al 99 % durante días y 6-12 GB de log al día). Causa: usuarios de hosting con UID distinto en el master y en el nodo (musedockcomcalamar 1000 contra 1020, relaybuildcom, telehubtv, relayhopcom, bombersdepalmacom, layerdomainscom). Las ACL se guardan ordenadas por UID y rsync -A las veía distintas en cada ciclo. Se igualaron los UID/GID en el nodo y la CPU de lsyncd bajó del 99 % al 3 %. El panel asigna a los hostings nuevos el UID de la banda 20000-59999 en el master y lo reproduce en el nodo; si ya está ocupado allí, asigna otro y lo deja en el registro como system.uid_conflict, y el nuevo aviso lo hace visible.',
                        'Bloqueos de Cloudflare (CF Guard): el escudo quitaba y volvía a poner el proxy naranja una y otra vez (14 cambios en una hora) con una línea de operadora inestable. Ahora hacen falta 5 fallos seguidos para bloquear una IP (antes 2) y solo se restaura cuando todos los caminos vistos en la ventana de restauración están vivos y limpios ahora, no solo el que queda tras caducar la sonda de otro.',
                    ],
                ],
            ],
            [
                'version' => '1.0.414',
                'date' => '2026-11-07',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Correo → editar buzón → «Enviar copia a…» admite varias direcciones (separadas por comas). Ahora la copia es un alias con el nombre del propio buzón que lo incluye a él («hello@x → hello@x, master@y»), así que copia también lo que entra por los alias y por el catch-all del dominio (antes, recipient_bcc_maps de Postfix: una sola dirección y sin catch-all). El icono de copia de la lista de buzones y la herramienta MCP mail_domain («copies») lo muestran. Los buzones con la copia antigua lo indican y pasan al sistema nuevo al guardarlos.',
                        'MCP: mail_alias_update (cambiar el destino de un alias o pausarlo; avisa si un buzón deja de quedarse su correo), mail_alias_delete (explica antes si el correo se quedará en el buzón, irá al catch-all o rebotará, y qué alias apuntan ahí; con varios alias del mismo nombre se elige por destino) y mail_mailbox_delete (se niega si el buzón tiene correos, papelera incluida, o si un alias o el catch-all le entrega, salvo confirmación expresa; si tenía copias, su alias pasa a reenviar a ellas antes de borrarlo). Las tres primero dan el plan y se replican a los nodos de correo. No están en la conexión OAuth directa.',
                        'Guía Mail / Dominios: sección «Buzones, alias y copias» con la regla (hello@, webmaster@, notify@ y el resto alias) y los pasos para pasar un buzón a alias.',
                        'Ajustes → Avisos: botón «Desconectar todos los avisos (Telegram y correo)» arriba del todo. Corta de golpe, en el master y en todos los nodos, cualquier mensaje por correo y por Telegram (también los del relevo y los críticos; se siguen apuntando en el monitor). Pide confirmación en una ventana y la contraseña del administrador, queda registrado en el log y se reactiva con el mismo botón. Las pruebas de Telegram con un token escrito a mano en el formulario siguen funcionando.',
                    ],
                    'fixed' => [
                        'Copia de ficheros en un solo sentido: solo el master envía y un slave solo recibe. Antes nada miraba el rol al arrancar lsyncd (federación, worker, botones, MCP), así que un slave podía quedarse enviando al master y pisar ediciones recientes con copias viejas. Ahora generar o recargar lsyncd en un slave se niega y lo para y desactiva; el worker lo vigila en cada ciclo (para el del slave, arranca el del master si la copia en vivo está activada) y al degradar un nodo a slave se para al instante. En un relevo el sentido se invierte solo.',
                        'Bloqueos de Cloudflare: ya no llega un correo por cada IP de Cloudflare que se bloquea o vuelve a responder (llegaban uno o dos por minuto cuando las operadoras bloqueaban y desbloqueaban IPs a ratos, p. ej. en partido). Esos avisos quedan solo en el historial de Ajustes → Bloqueos Cloudflare; por correo y Telegram solo llegan los cambios de proxy que hace el escudo (quitado / puesto de nuevo).',
                        'El escudo de bloqueos de Cloudflare no quitaba el proxy a los dominios que apuntan por CNAME a mortadelo.musedock.com o mortadelo.screenart.es (p. ej. finder.musedock.com): el servidor se resuelve a sí mismo como 127.0.1.1 (/etc/hosts), la sonda comprobaba «el origen» en su propia máquina y el escudo lo daba por no válido. Ahora el origen se resuelve por el DNS (con respaldo a 1.1.1.1 / 8.8.8.8) y se descartan IPs locales o privadas.',
                    ],
                ],
            ],
            [
                'version' => '1.0.413',
                'date' => '2026-11-07',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Avisos de lsyncd que rebotaban («degradado» / «recuperado» cada pocos minutos): un reinicio de lsyncd provoca un reescaneo con una cola enorme que sube y baja del umbral y cada oscilación mandaba su correo. Ahora solo avisa si el problema aguanta 10 minutos seguidos y el «recuperado» solo sale tras 10 minutos estable (ajuste alerts_lsyncd_grace_seconds, 600 por defecto; 0 = como antes).',
                        'Al crear un hosting ya no se reinicia lsyncd: vigila /var/www/vhosts/ entero y toma la carpeta nueva por inotify (la copia a los nodos tarda unos 15 s, el delay de lsyncd). El reinicio reescaneaba todo el árbol y disparaba los falsos avisos. Aplica al alta por el panel y por el MCP; el borrado de hosting sigue reiniciándolo.',
                    ],
                ],
            ],
            [
                'version' => '1.0.411',
                'date' => '2026-10-26',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'La casilla «quitar de Caddy» de Suspender no llegaba a las réplicas (dejaban una página de mantenimiento en lugar de quitar la ruta, y un relevo habría tapado el sitio que sirva ese dominio después, p. ej. el CMS). Ahora la orden a los nodos lleva remove_caddy y la réplica lo hace igual; el mensaje dice que no se borra nada y que Activate lo deshace.',
                    ],
                ],
            ],
            [
                'version' => '1.0.409',
                'date' => '2026-10-24',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'La promoción se bloquea sin testigos, frescura conocida o aislamiento remoto verificado. La falta de respuesta ya no acredita fencing. Esto puede requerir intervención en una caída real.',
                        'El dato de frescura exige recepción streaming y un gap de replay medido; no se acepta inventario vacío ni marcas de tiempo futuras.',
                    ],
                    'added' => [
                        'Actualizador solo de código con vista previa y commit fijo; rechaza cambios locales, divergencias y retrocesos. No ejecuta migraciones ni reinicia servicios.',
                        'Guardián de arranque estricto opcional, con dependencias Requires/After y vista previa de instalación. No se instala automáticamente. Requiere validación y ventana de mantenimiento.',
                    ],
                ],
            ],
            [
                'version' => '1.0.408',
                'date' => '2026-10-22',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Aviso «PHP sin parchear»: cada nodo compara cada 6 horas su PHP con la versión corregida de cada rama (CVE-2026-109618/109619) y avisa con el comando para actualizar solo esa rama; también avisa de procesos (panel, Octane, Horizon) que siguen con el PHP viejo en memoria tras actualizar. Mínimos ajustables con php_min_versions.',
                        'El aviso «Desincronización entre nodos» del Dashboard enseña las operaciones fallidas: el número de «Fallidos» abre una ventana con cada operación (nodo, acción, dominio, intentos, fecha y error) para decidir antes de pulsar «Sincronizar Todo».',
                    ],
                ],
            ],
            [
                'version' => '1.0.407',
                'date' => '2026-10-21',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'En las réplicas de correo los dominios tenían la clave pública DKIM vacía (el master solo mandaba la privada): ahora la réplica la calcula a partir de la privada al recibir el dominio y el worker rellena las que faltan; así el panel de la réplica puede compararla con el DNS.',
                        'opendkim-testkey del panel (mail_domain_verify) ahora usa -k con la clave privada y marca fallo con «keys do not match»; sin -k daba «key OK» aunque el DNS tuviera otra clave.',
                    ],
                    'added' => [
                        'La columna DKIM de la lista de dominios de correo compara de verdad con el DNS (OK / DNS distinto / Sin DNS / Missing); el worker lo comprueba cada 10 minutos y el filtro «DKIM sin OK» agrupa los casos malos.',
                    ],
                ],
            ],
            [
                'version' => '1.0.403',
                'date' => '2026-10-20',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Bloqueos de Cloudflare: las redirecciones que no son www (dominio antiguo → nuevo) van en un solo sentido. Si el destino se bloquea, el origen también pasa a directo; si solo se bloquea el origen, el destino no se toca (antes cineautor.org dejaba en directo a cineautor.tv). dominio ⇄ www sigue siendo un solo sitio.',
                        'El envío autenticado de la aplicación por 127.0.0.1:587 y <IP VPN>:587 salía sin firma DKIM: el panel creaba esos bloques de master.cf sin smtpd_milters (el milter general apunta a un socket que no existe). Ahora el bloque nuevo lo lleva y se reparan los que ya existen (idempotente, con postfix check y marcha atrás si falla).',
                        'La ruta del socket de OpenDKIM no va fija: se lee de cada servidor (asterisk y obelix la tienen distinta) y se usa en main.cf (si apunta a un socket que no existe) y en los bloques 587 (si no la heredan).',
                        'La copia del relay de reserva ya no deshace un selector DKIM arreglado a mano (obelix con la clave satelite): si el dominio ya firma con otro selector cuya clave existe, no reescribe key.table ni signing.table.',
                    ],
                ],
            ],
            [
                'version' => '1.0.402',
                'date' => '2026-10-20',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        '«Enviar copia a…» no copiaba lo que llegaba por un alias (info@ → support@): Postfix busca la copia con la dirección original, antes de expandir el alias. Ahora el mapa mira también los alias activos que apuntan directamente a un buzón con copia (catch-all excluidos); el worker reescribe el mapa de cada nodo al actualizar, con vuelta atrás si falla.',
                    ],
                ],
            ],
            [
                'version' => '1.0.401',
                'date' => '2026-10-20',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Bloqueos de Cloudflare: dominio, www.dominio y los nombres que redirigen entre sí conservando la ruta son un solo sitio. Si uno tiene la IP bloqueada se quita el proxy a todos a la vez, y no vuelve a ninguno hasta que todas sus IPs están estables (antes www.nycinfest.com iba directo pero redirigía a nycinfest.com, que seguía con la IP bloqueada).',
                        'Las redirecciones entre nombres se detectan solas en cada lectura del inventario; no se agrupa por CNAME y los nombres de «Nunca tocar» van solos.',
                        '«Enviar copia a…»: guardar un buzón sin cambiar la copia no instalaba el mapa de Postfix. Ahora lo reintenta siempre y hay autocuración: el worker de cada nodo lo instala si algún buzón activo tiene copia y Postfix no lo lleva (cubre también las réplicas).',
                    ],
                ],
            ],
            [
                'version' => '1.0.400',
                'date' => '2026-10-20',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        '«Enviar copia a…» no llegaba a instalar el mapa de Postfix: la prueba postmap devuelve 1 cuando la clave no existe y se tomaba por un fallo, deshaciendo el mapa cada vez. Ahora solo un error real lo deshace.',
                    ],
                    'added' => [
                        'Icono de copia automática junto al buzón: se ve a simple vista cuáles tienen una copia y, al pulsarlo, un modal muestra la dirección a la que se copia.',
                        'Lista de dominios de correo: búsqueda (dominio, cliente, nodo), filtro por tipo (solo webs del panel, sin web, con/sin buzones, DKIM sin OK, no activos) con contador, y ordenación por columna.',
                    ],
                ],
            ],
            [
                'version' => '1.0.399',
                'date' => '2026-10-20',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        '«Enviar copia a…» por buzón (Correo → editar buzón): cada mensaje se queda en el buzón y además se manda una copia a otra dirección, con recipient_bcc_maps de Postfix (un alias sustituye la entrega al buzón, no la copia). Viaja a las réplicas de correo; el mapa se instala solo al configurar la primera copia, con vuelta atrás si falla.',
                        'Buzones y alias ordenables: clic en la cabecera de una columna ordena la tabla (email, destino, cuota, correos…); otro clic invierte.',
                        'MCP mail_domain muestra la copia de cada buzón.',
                    ],
                ],
            ],
            [
                'version' => '1.0.398',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'El bloqueo de ficheros sensibles llega al momento a los demás nodos: el master avisa a cada nodo, que rehace la ruta de Caddy de esa web sin esperar a la reposición de rutas.',
                        'Interruptor «Ficheros sensibles de la web» en Editar hosting: activa o quita el bloqueo (404) de volcados, logs, .env, vendor… de esa web, enseña lo que ahora se puede descargar y la lista viaja al otro nodo con la configuración de relevo.',
                    ],
                ],
            ],
            [
                'version' => '1.0.397',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Seguridad: bloqueo opcional (404) de ficheros sensibles (volcados .sql, logs, .env, .git, vendor, database, storage/logs…) en los hostings con docroot en httpdocs, activable por hosting con bin/sensitive-files-apply.php (--all lista lo expuesto, --apply activa, --revert quita).',
                    ],
                ],
            ],
            [
                'version' => '1.0.395',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Lo que crea un usuario de trabajo (VS Code, agentes) dentro de una web pasa al usuario de la web al momento (cada minuto), y solo avisa si no pudo corregirlo (perm_guard_instant=0 lo apaga; perm_guard_instant_users).',
                        'Al añadir un alias a un hosting se quita la ruta de redirección suelta que el mismo dominio tuviera en Caddy (quedaba huérfana y podía tapar al alias).',
                        'Ayuda del cambio de rol: durante el reenvío de visitas el nuevo master ve la IP de la VPN del nodo antiguo, no la del visitante; qué hacer (fail2ban, límites por IP) y por qué no se usa el protocolo PROXY.',
                        'perm_guard_mode pasa a fix por defecto: la revisión diaria corrige y no manda el aviso de corregidos.',
                        'ACL por defecto en las carpetas de cada web (web-permissions.php --acl y la revisión diaria): lo que cree un usuario de trabajo queda legible por la web.',
                    ],
                ],
            ],
            [
                'version' => '1.0.394',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Los avisos de «ya está bien» (nodo preparado, servicio recuperado) ya no se contradicen con la explicación del pie: sirve para el aviso y para su recuperación.',
                        'El promote quita read_only de todos los ficheros de configuración de MariaDB, no solo del primero que exista.',
                    ],
                ],
            ],
            [
                'version' => '1.0.393',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Tras promover, el panel verifica que PostgreSQL no está en recuperación y MariaDB no está en solo lectura; si no, el cambio se deshace antes de mover el DNS.',
                        'Nuevo cluster-switch mysql-rejoin <ip-vpn-del-master>: rehace solo la MariaDB de un nodo como réplica del master actual.',
                        'Postfix se quedaba parado en el nodo que pasaba a copia: ahora el cambio anota que lo paró para sincronizar los buzones y lo arranca al reincorporarse.',
                        'Tras un cambio de mando, la MariaDB del nodo promovido podía quedarse en solo lectura (webs con 500): el criterio de «MariaDB no está en replicación» miraba solo los ajustes; ahora mira también si de verdad es una réplica (SHOW SLAVE STATUS).',
                    ],
                ],
            ],
            [
                'version' => '1.0.392',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Caddy se recargaba entero ~3 veces por minuto (comparación literal de las políticas TLS): ahora se comparan en forma canónica y no se reescribe lo ya aplicado hace menos de una hora (menos 525 sueltos de Cloudflare).',
                        'Avisos del cambio de mando explícitos y con el servidor que avisa: en marcha, hecho (X es MASTER y H pasa a SLAVE), abortado (todo sigue en H) o a medias. Sin los avisos genéricos de promoción/degradación durante un cambio planificado.',
                        'La última sincronización de buzones se hace ANTES de apartar el servidor (con Postfix parado y Dovecot arriba): apartar para Dovecot y la sincronización posterior fallaba en los 39 buzones (cambio Filemon → Mortadelo del 19-10).',
                        '«Comprobar» sincroniza un buzón de prueba con la copia antes de apartar el servidor, y el aviso de fallo incluye el motivo; antes fallaba tras apartar y dejaba las webs caídas ~75 s.',
                        'El panel de rescate carga también los certificados de Let\'s Encrypt de los demás nombres con los que se entra al panel (hosts extra de la guarda de Cloudflare, nombre por defecto del DNS, lista panel_rescue_extra_names).',
                    ],
                ],
            ],
            [
                'version' => '1.0.391',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'El panel de rescate de un nodo apartado usa el certificado real del nombre del panel (Let\'s Encrypt, si sigue vigente): Chrome ya no lo bloquea por HSTS y se puede usar el botón de reincorporar entrando por el nombre.',
                        'El vigilante de cambios del sistema no avisa de las tareas de /etc/cron.d que el panel enciende o apaga al cambiar de rol (*.musedock-off y los 15 min siguientes).',
                    ],
                ],
            ],
            [
                'version' => '1.0.390',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Cambio de mando más corto: primero lo que hace servir (bases con escritura, Caddy, puertos) y el reenvío de visitas desde el nodo anterior; lo lento después. Queda medido en el paso «Sirviendo con escritura».',
                        'Plan DNS: el nombre del panel y las comprobaciones propias salen como «se quedan donde están», no como aviso.',
                    ],
                ],
            ],
            [
                'version' => '1.0.389',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Un cambio de mando se deshacía por un paso de MariaDB en un nodo donde MariaDB no está en replicación: ahora se omite, y solo falla si está en replicación y no responde.',
                        'Tras un cambio revertido, el nodo apartado se reincorpora solo como copia (con su botón y reintento automático), sin ejecutar demote a mano.',
                        '«Comprobar» detecta ese caso antes de apartar al master.',
                        'Avisos del cambio fallido: un solo mensaje corto, sin volcado de pasos ni copia reenviada; sin avisos de permisos ni de webs caídas si la promoción se deshace.',
                    ],
                ],
            ],
            [
                'version' => '1.0.388',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Lo que se creaba o cambiaba en el master (hostings, usuarios del sistema, buzones y alias de correo, la configuración del relevo y de la guarda de Cloudflare) esperaba a la siguiente vuelta del cron del clúster para llegar a las réplicas (hasta un minuto; la configuración del relevo, hasta 30). Ahora, al encolar cualquier operación hacia las réplicas, el master pide procesar la cola en el momento, en segundo plano y una sola vez por petición, con el mismo cerrojo que el cron y solo en el master sin apartar; el cron sigue de respaldo. Al guardar los ajustes de la guarda de Cloudflare o cambiar sus nombres extra, además, se envía la configuración al instante.',
                    ],
                    'added' => [
                        'Prueba tests/cluster_kick_test.php (14).',
                    ],
                ],
            ],
            [
                'version' => '1.0.387',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Hueco del relevo automático en una cadena de caídas: tras un relevo por caída la lista de servidores seguía diciendo «principal = el titular» aunque mandaba el otro, así que, si caía el que manda ahora, la réplica no veía ninguna caída y no se promovía sola. Ahora cada nodo alinea los papeles de su lista con quien manda de verdad en cada vuelta del vigilante; no toca la lista con más de dos servidores ni en un master apartado, y no cambia el titular de la vuelta automática.',
                        'Una réplica atrasada podía promoverse sola y perder lo escrito en el master: el relevo automático comprueba ahora que sus bases de datos estaban al día hace poco (replica_fresh_at, margen failover_fresh_max_minutes = 30, contado desde que cayó el master); si no, avisa y decide una persona con «Tomar el mando». failover_require_fresh = 0 lo desactiva.',
                        'Un master que vuelve apartado y no se reincorpora solo como copia ya no queda a la espera de un «demote» manual: el panel lo anota y muestra en todas las páginas de ese servidor (también el Dashboard) un aviso rojo con el motivo y un botón «Reincorporar como copia de …» (segundo plano, con confirmación; descarta lo que el nuevo master no tenga); reintenta solo cada 5 minutos; y manda un correo explicativo al apartarse (qué pasó, qué hacer, qué se pierde) que repite cada 6 horas mientras siga pendiente.',
                        'La comprobación de un cambio de mando asustaba de más con dominios de otra cuenta de Cloudflare: los nombres de máquina que se quedan ya no salen como «no se puede mover» y, para un dominio fuera de las cuentas del panel, se mira su DNS público: si apunta directo a la IP de este servidor avisa de verdad; si va por Cloudflare con proxy se muestra aparte como información (destino no visible; si es CNAME a un nombre que se mueve, irá con él). Si el dominio es de otra cuenta y su CNAME se ve en el DNS público (sin proxy) y acaba en un nombre que se mueve, va con él. Prueba tests/dns_plan_test.php (16). La guía /docs/failover-modes explica la fórmula recomendada: nombre de servicio que se mueve (CNAME a él) y nombre de máquina fijo para entrar al panel.',
                        'Un dominio que sirve una aplicación (no un hosting del panel) no lo vigilaba ninguna guarda de bloqueos de Cloudflare (caso app.agent8ai.com: CNAME con proxy añadido por una aplicación directamente a Caddy, con la zona en otra cuenta). Nuevo ajuste «Nombres extra a vigilar» (Ajustes → Bloqueos Cloudflare o cf-guard-worker.php --add-host=NOMBRE): nombres exactos que la guarda trata como los de un hosting si su registro está en una zona de las cuentas de ese panel; se copia al otro nodo con la configuración. Prueba tests/cf_guard_sync_test.php (24).',
                    ],
                    'added' => [
                        'Documentación del relevo ampliada (/docs/failover-modes): qué vigila el relevo automático (el «principal» de la lista de servidores, que debe reflejar quién manda), qué pasa en una cadena de caídas y los casos en que queda todo parado hasta que alguien actúe, y qué ocurre si cae toda la red de un sitio.',
                    ],
                ],
            ],
            [
                'version' => '1.0.386',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Caddy sin el puerto 80 tras tomar el mando (Obelix): arrancó con la configuración guardada, sin :80, y http://dominio daba «conexión rechazada». El panel crea ahora un servidor :80 con la redirección http → https (deja pasar el desafío HTTP-01 de los certificados) solo si nadie más escucha en el :80, solo creando su propia clave. El preflight y el dashboard avisan si Caddy está activo y nada escucha en el :80. Prueba tests/caddy_http_test.php (16).',
                        'Etiquetas del dashboard como píldora blanca con letra verde («Réplica completa» en la tarjeta de nodos): las clases «subtle» de Bootstrap 5.3 son claras por defecto y rompían el tema oscuro. Ahora usan los colores del tema y todas las etiquetas del panel pasan a ser rectangulares con las esquinas casi rectas.',
                    ],
                    'added' => [
                        'Toda la documentación del panel por MCP, solo lectura: docs_catalog lista y clasifica las guías de /docs por grupo y categoría, docs_search busca en su contenido completo y docs_read lee una guía entera por su URL (por partes si es larga). Solo texto de ayuda, sin datos del servidor, y solo URLs de /docs/.',
                        'Documentación del correo ampliada (/docs/mail/ha y /docs/mail/webmail): qué se replica entre los dos nodos y qué no (un borrado en un nodo se copia al otro; las identidades del webmail viajan con la réplica de PostgreSQL), comprobaciones del correo antes de pasar el mando y por dónde sale el correo del webmail.',
                        'Las guías «Cluster: guía base» y «Federation» existían pero no salían en el índice ni en el buscador de /docs; ahora sí. Prueba tests/mcp_docs_test.php (18).',
                    ],
                ],
            ],
            [
                'version' => '1.0.385',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'La copia horaria de la base del panel mandaba un correo a root cada hora: pg_dump, lanzado con runuser desde /root, se quejaba de no poder entrar en ese directorio (24 correos al día). La tarea empieza ahora en /tmp; el actualizador reescribe el fichero.',
                        'El aviso del correo del sistema en nodos relé o de envío (asterisk, Obelix) se comprueba ahora con hechos: si en el registro de Postfix ese correo (destinatarios sin dominio, como root) se entrega, no muestra nada; si rebota, avisa en amarillo con el motivo y qué hacer; si no hay correo reciente, queda como información.',
                        'Tras actualizar el panel, el dashboard seguía mostrando avisos que la versión nueva ya no da (correo del sistema y reglas de iptables repetidas), porque cada aviso es un resultado guardado que solo se recalcula cada 30 o 15 minutos. Ahora cada resultado guardado lleva la versión del panel que lo calculó: si no coincide con la instalada, el dashboard no lo muestra y el cron del clúster lo recalcula en ≤ 1 minuto.',
                    ],
                ],
            ],
            [
                'version' => '1.0.384',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'La página «Changelog» salía con los títulos pero sin ningún texto: la vista solo leía entradas en formato bilingüe (es/en) y la mayoría de las versiones recientes son una lista simple. Ahora acepta los dos formatos y recupera el contenido de más de cien versiones.',
                    ],
                    'added' => [
                        'php bin/recheck-now.php: hace que el cron del clúster repita en ≤ 1 minuto la revisión de preparación para tomar el mando y la auditoría del firewall, para que un aviso ya corregido desaparezca sin esperar.',
                    ],
                ],
            ],
            [
                'version' => '1.0.383',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Enlaces «Correo de las webs» (auditoría) y «Capturado» en la barra de pestañas de Correo, para llegar a esas pantallas sin pasar por la ficha de un hosting.',
                    ],
                    'fixed' => [
                        'El aviso de reglas de iptables repetidas contaba duplicados en cadenas que nadie usa (asterisk: «3 reglas repetidas» de ufw-before-*, que no enlaza ninguna regla de INPUT). Ahora solo avisa de los duplicados de cadenas que se usan; los demás salen como información. Además dice cuando ufw figura activo pero no está enlazado a INPUT (lo que se añada con ufw allow/deny no se aplicaría). Prueba tests/firewall_dups_test.php (7).',
                        'En los nodos de relé o de envío (asterisk, Obelix) el aviso del correo del sistema salía siempre como «no preparado para tomar el mando», aunque el panel decide a propósito no tocarlo: el correo de cron y de root se entrega al servidor de correo de ese dominio y llega a un buzón real si hay alias o catch-all. Ahora se muestra solo como información; los demás casos siguen siendo aviso.',
                        'El fichero compilado de Python bin/__pycache__/edge-guard-probe.cpython-310.pyc estaba dentro del repositorio: se quita del seguimiento, se ignora y la prueba de la sonda ya no lo genera.',
                        'Historial de cambios: se añaden las versiones 1.0.364, 1.0.376 y 1.0.378, que faltaban, y cada entrada queda en la versión en la que se publicó.',
                    ],
                ],
            ],
            [
                'version' => '1.0.382',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'El modo «capturar»/«bloquear» no se podía aplicar: el panel escribía el sendmail_path sin comillas y el «=» de --site= rompía la configuración de PHP-FPM (php-fpm -t lo rechazaba). Ahora va entre comillas dobles; los pools antiguos sin comillas se siguen leyendo.',
                        'Postfix rechazaba todo envío autenticado porque pgsql-sender-login.cf tenía la contraseña vacía (451 4.3.0 Temporary lookup failure). El panel ya no escribe nunca ese mapa sin contraseña y el preflight avisa si algún pgsql-*.cf tiene la contraseña vacía con la base por red.',
                        'La auditoría de correo de las webs contaba como «enviado» lo entregado a otro nodo para salir fuera: ahora lo cuenta aparte y explica que el resultado final (por ejemplo un rechazo de Gmail) está en el registro de ese nodo.',
                    ],
                    'added' => [
                        'Pruebas: tests/mail_capture_test.php (31) y tests/system_mail_test.php (24).',
                    ],
                ],
            ],
            [
                'version' => '1.0.381',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'La sonda de bloqueos de Cloudflare ya no pide la portada de 28 webs cada minuto: cada comprobación era un GET / completo que Cloudflare reenviaba al servidor (~120 portadas de WordPress por minuto, CPU media de Filemon del 2 % al 37-55 %). Ahora solo se hace el saludo TLS con certificado válido (CHECK=tls por defecto; CHECK=http vuelve al modo antiguo): ninguna petición llega a PHP. Los fallos se distinguen (timeout, unreach = fallo local, reset, cert, tlserr). Panel y CMS comparten el resultado 45 s. Hay que copiar el script nuevo a b250.',
                        'El aviso de correo del sistema decía «usuario@$mydomain» en vez del dominio real en los nodos con myorigin = $mydomain (Obelix): ahora se lee el valor expandido.',
                        'Texto y botones ilegibles sobre los avisos de color del dashboard: el texto secundario y los botones outline-light del tema oscuro eran grises sobre amarillo y rojo. Ahora, sobre amarillo/cian el texto secundario es oscuro y sobre rojo/verde/azul es blanco (botón «Cluster» blanco); regla global del tema. La fecha de «revisado» sale como 2026-10-19 07:58 UTC.',
                    ],
                    'added' => [
                        'SMTP autenticado para las webs (bin/web-smtp.php): que la aplicación mande identificándose en el servidor de correo del panel (DKIM y SPF del dominio) y no por el sendmail local sin autenticar. Crea la cuenta web-<usuario> en el dominio de la web o en el de correo por defecto (web_smtp_default_domain), guarda las credenciales en .musedock-smtp.php (0600, fuera de la carpeta pública) y configura la app: mu-plugin en WordPress (reescribe el origen a la cuenta y deja el original en Reply-To para que el DKIM alinee) o claves MAIL_* del .env en Laravel (con copia previa). Después el envío local sin autenticar de esa web pasa a «capturar» o «bloquear».',
                        'Informe «Correo de las webs: auditoría» (/mail/web-audit y bin/web-smtp.php --report): por hosting, mensajes, enviados/rebotados, motivos de rechazo (5.7.26…), si ya tiene SMTP autenticado, modo del envío local, SPF/DMARC/DKIM y una propuesta; el correo del sistema se separa del de las webs. Botón por fila para configurar su SMTP. Pruebas: tests/web_smtp_test.php (23).',
                        'Correo de las webs (PHP): permitir, capturar o bloquear, por hosting. Una web PHP/WordPress manda con mail()/wp_mail() por el sendmail local sin autenticar (Gmail lo rechaza; una web hackeada puede mandar spam desde la IP del servidor). Cada hosting tiene un modo en su pool de PHP-FPM (sendmail_path): permitir (como siempre), capturar (no sale: se guarda con web, usuario, hora y destinatarios) o bloquear (no sale y PHP recibe error). No afecta a webs con SMTP autenticado, ni al cron ni a los avisos del sistema. Se cambia en Cuentas → editar → «Correo de la web (PHP)» o por MCP (hosting_php_settings, mail_mode); pantalla «Correo de las webs capturado» (/mail/web-capture); límites por usuario; php-fpm -t y marcha atrás; un sendmail_path propio no se pisa. Modo por defecto de hostings nuevos: hosting_mail_default_mode (sin fijar: instalación sin hostings → capturar, con hostings → permitir).',
                        'Auditoría de solo lectura del correo por sendmail (php bin/mail-audit.php): por usuario local, mensajes, destinatarios, enviados/rebotados, remitentes y destinos.',
                        'Guía del panel /docs/web-mail y pruebas tests/mail_capture_test.php (26).',
                    ],
                ],
            ],
            [
                'version' => '1.0.380',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'El correo del sistema solo se entrega en local si el origen es el nombre del propio servidor (myhostname). En un nodo relé el origen es un dominio con correo real (muserelay.com en asterisk) y añadirlo a mydestination habría capturado todo lo que ese nodo manda hacia ese dominio: ahora se salta y se explica. Un dominio de correo dado de alta en el panel, o un nombre con MX público, tampoco se toca. Pruebas: tests/system_mail_test.php (19).',
                    ],
                    'added' => [
                        'Guía del panel «Correo del sistema (cron, root)» (/docs/system-mail): qué es, por qué rebota, qué comprueba el panel, cuándo lo arregla solo y cuándo no, cómo probarlo en un nodo y deshacerlo. Los avisos de correo del sistema, cola grande y tareas duplicadas llevan «Ver guía» en el dashboard y la referencia en el correo.',
                    ],
                ],
            ],
            [
                'version' => '1.0.379',
                'date' => '2026-10-19',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Aviso en el panel (readiness de cada nodo) de que el correo del propio servidor (cron, root) saldrá y rebotará: dominio de origen no local para Postfix, cola de Postfix por encima de un umbral (mail_queue_warn, 100 por defecto) y tareas del panel duplicadas entre un crontab de usuario y /etc/cron.d. Caso real: 1.305 avisos de cron reintentándose en asterisk.',
                        'El panel entrega en el propio servidor el correo del sistema (cron, root): si el dominio de origen no es local para Postfix, lo añade a mydestination. No toca nada si el dominio es virtual/relay/transporte, si no se pudo comprobar o si mydestination es propio del administrador; copia de main.cf, postfix check y marcha atrás. Ajuste mail_system_local_mode (warn por defecto, auto, off); manual con bin/mail-system-local.php (--apply).',
                        'Pruebas: tests/cluster_guard_test.php pasa a 71 comprobaciones y tests/system_mail_test.php (14).',
                    ],
                ],
            ],
            [
                'version' => '1.0.378',
                'date' => '2026-10-18',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'El panel crea las carpetas de trabajo que exige cada pool de PHP-FPM (tmp, sesiones): sin upload_tmp_dir, PHP solo recibe los primeros 16 KB del cuerpo de una petición (el MCP de musedock.com rechazaba todo update_post de más de 16 KB y la sonda del CMS se quedaba en 16 KB). web-permissions.php --laravel-dirs, que lanzan el relevo y la revisión diaria, crea las que falten dentro de /var/www/vhosts/<web>/ con el usuario y grupo del pool, sin tocar lo que existe.',
                        'Avisos de nodo agrupados en un solo correo: los avisos de servicio caído, réplica, copia de ficheros, nodo, correo, testigos, preparación para el relevo, permisos y errores web se apuntan y el cron del clúster los envía juntos cuando el más antiguo lleva 60 s (asunto «N avisos del clúster: …», cuerpo con todos numerados y con hora). Un solo aviso sale igual que antes. Ajuste alerts_digest_seconds (0 = no agrupar). Los avisos de seguridad e informes salen al momento. Si no se puede apuntar, sale como siempre.',
                        'Prueba tests/notification_digest_test.php (19 comprobaciones).',
                    ],
                ],
            ],
            [
                'version' => '1.0.377',
                'date' => '2026-10-18',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'La sonda de bloqueos de Cloudflare ya no depende de que la máquina tenga ruta IPv6: la comprobación de control y la IP pública van por IPv4 explícito (b250 no tiene ruta IPv6 y daba «red inalcanzable» inmediato, que no es un bloqueo).',
                        'vigila-memoria (y unidades parecidas) bloqueaba el ready: true del preflight de la réplica: una unidad que el master no tiene habilitada y a la que le falta su programa en la réplica ya no cuenta como problema (se omite y se anota); las habilitadas en el master siguen avisando.',
                    ],
                ],
            ],
            [
                'version' => '1.0.376',
                'date' => '2026-10-18',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Una réplica sin correo local seguía en «error» por «PostgreSQL local no responde en el nodo de mail»: en una réplica la comprobación de la base de datos de correo ya no es un fallo y no pausa la cola; un principal con PostgreSQL caído sigue dando «down».',
                        'Los alias no llegaban a la ruta de Caddy de las réplicas (img.picalias.com sin ruta ni certificado en Filemon tras el relevo): el reparador de rutas ya rehace la ruta del hosting si le faltan alias entre sus hosts.',
                    ],
                    'added' => [
                        'Pruebas: tests/mail_node_standby_test.php (14 comprobaciones).',
                    ],
                ],
            ],
            [
                'version' => '1.0.375',
                'date' => '2026-10-18',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Un nodo réplica salía en «error» en el panel principal solo porque su correo está parado a propósito: la revisión de correo exigía los puertos 25, 587 y 993 también a las réplicas (esclavo, aislado por un relevo o con PostgreSQL en recuperación). Ahora el nodo informa de su papel y, si es réplica, los puertos cerrados se muestran como «en espera» y no cuentan como fallo; si vuelve a ser principal, se exige todo otra vez.',
                        'El informe de la sonda de bloqueos de Cloudflare se entrega en partes cuando pasa de ~15 KB (una entrega cada 21 s): el servidor del CMS cortaba el cuerpo a 16 KB y rechazaba el informe completo (la causa de fondo, una carpeta tmp que faltaba en el pool de PHP, se corrigió después, ver 1.0.378).',
                    ],
                    'added' => [
                        'Pruebas: tests/mail_node_standby_test.php y tests/edge_probe_test.py (22).',
                    ],
                ],
            ],
            [
                'version' => '1.0.374',
                'date' => '2026-10-18',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'La copia de ficheros salía sin exclusiones ni llave SSH en el nuevo principal (Obelix) y habría copiado y borrado .claude, logs, sessions y storage/framework: la copia de ajustes entre nodos mandaba como cadena vacía lo que el emisor nunca configuró y el receptor perdía sus valores por defecto. Ahora el emisor omite esas claves vacías, el receptor no las copia y quien lee trata el vacío como «sin definir»; filesync_configure se niega a aplicar si las exclusiones o la llave salen vacías (la copia es un espejo que borra)',
                    ],
                ],
            ],
            [
                'version' => '1.0.373',
                'date' => '2026-10-18',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Los parámetros de réplica de PostgreSQL los pisaba cualquier fichero posterior de conf.d (15-musedock-standby-params.conf se leía antes que 90-replica-obelix.conf con max_wal_senders = 5 y el arranque como réplica fallaba otra vez en asterisk). Ahora se llama zz-musedock-standby-params.conf (el último en cargarse; el nombre antiguo se migra y se borra) y se comprueba el valor efectivo: si algo lo sigue contradiciendo, se fija también en postgresql.auto.conf, que PostgreSQL lee la última',
                        'pg_rewind fallaba en Ubuntu porque postgresql.conf está en /etc/postgresql y no en el directorio de datos, y se caía siempre a la copia completa (570 MB en asterisk): ahora se le pasa --config-file cuando hace falta y la versión lo admite (PG ≥ 16, comprobado mirando su ayuda)',
                    ],
                ],
            ],
            [
                'version' => '1.0.372',
                'date' => '2026-10-18',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'La sonda de bloqueos de Cloudflare informa a varios paneles (URL=https://a:8444,https://b:8444, RESOLVE=ip1,ip2 por posición): entrega el mismo informe a todos y solo se queja si ninguno lo acepta, así que una réplica o un nodo apartado no llenan el correo y no depende de qué servidor manda',
                        'bin/portal-license.php: estado de la licencia del portal en este nodo y --renew (como root) para renovarla a mano',
                    ],
                    'fixed' => [
                        '«Bloqueos Cloudflare» no protegía nada tras el relevo: su configuración vivía solo en el panel donde se guardó (el nuevo master la tenía apagada y sin sondas) y las sondas informaban a una IP fija del anterior. Ahora modo, minutos, exclusiones, zona y las huellas de las sondas (nunca los tokens) siguen al master; un master con esa pantalla en blanco no la manda (no pisa la de la réplica) y la adopta de ella al mandar, sin pisar nunca una configuración existente',
                        'La copia de configuración dejaba a una réplica vigilándose a sí misma cada 30 min: ahora se ignora el primario de la configuración si es una IP de este mismo servidor',
                        'Las alertas de tipo secondary, primary, light y dark salían con fondo claro y letra blanca (cuadro blanco sin texto visible en Bloqueos Cloudflare y en la pestaña de credenciales de MCP): ya se ven en el tema oscuro',
                        'El portal de clientes se paraba en el nuevo master: la licencia está ligada al nombre de máquina del anterior y solo pasa sola al nuevo si el servidor de licencias ya conoce el identificador del clúster, cosa que solo ocurría al renovar el nodo ligado (con más de 23 días de validez no renovaba nunca). Ahora se renueva una vez para registrarlo, la preparación del nodo avisa mientras falte y bin/portal-license.php (estado, --renew como root) lo hace a mano y enseña el motivo literal si el servidor de licencias rechaza',
                    ],
                ],
            ],
            [
                'version' => '1.0.371',
                'date' => '2026-10-18',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Un slave vigilaba su propia IP como si fuera el master: demoteToSlave no actualizaba cluster_master_ip y el latido (por la VPN, IP privada) no sustituía una IP pública ya guardada, así que el slave nunca habría notado que el master real caía. Ahora el demote guarda la IP del nuevo master, el latido sustituye una IP de este mismo servidor y el worker repara los nodos que ya la tenían mal',
                        'Una réplica de PostgreSQL no arrancaba con parámetros menores que los de su primario (max_wal_senders 5 frente a 10): el demote lo deshacía todo y dejaba el nodo sin PostgreSQL ni aviso. Ahora, antes de arrancar como réplica, iguala max_connections, max_worker_processes, max_wal_senders, max_prepared_transactions y max_locks_per_transaction con los del primario en conf.d/15-musedock-standby-params.conf (fuera del directorio de datos, sobrevive a la reconstrucción) y, si aun así falla, aplica los valores que pide el registro de PostgreSQL y arranca una vez más',
                        'Dovecot quedó fallido horas tras un reinicio: escucha en la IP de WireGuard y arrancó un segundo antes de que existiera. Dovecot, PostgreSQL y Postfix arrancan ahora después de WireGuard y Dovecot reintenta solo si falla',
                        'El master que pasó a mandar no copiaba ficheros a nadie (lsyncd sin instalar o sin activar). adoptPeerAsFileSyncTarget instala lsyncd si falta y el worker reintenta cada 10 min poner la copia en marcha hacia cada slave que contesta; en un slave lsyncd se instala pero queda parado',
                        'Un nodo registrado por un nombre de DNS que el relevo movió al propio servidor fallaba cada minuto con un error de TLS sin sentido: ahora el error lo explica y la preparación del nodo avisa (también de posibles duplicados)',
                        '«MCP directo: no se pudo mantener la ruta protegida» salía cada minuto sin motivo: ahora dice el motivo y no se repite (cada 30 min o cuando cambia) ni sale en un nodo apartado',
                        'Promover un nodo dejó al otro apartado y a nadie mandando: la orden de apartarse para el Caddy por el que llegó la petición, la respuesta se perdía y quien promovía abortaba sin deshacer nada. Ahora fence-self y unfence-self contestan antes y actúan 2 s después, quien los pide comprueba el estado (hasta 45 s) en vez de fiarse de la respuesta y, si la promoción se aborta tras pedir el aislamiento, reactiva al otro nodo (comprobado) y avisa',
                        'Una prueba ordenó apartarse a un servidor real (Filemon, dos veces): fenceOldMaster buscaba el nodo con LIKE %10.10.70.1%, que también casa con .154 y .156. Ahora el nodo se busca por host exacto (getNodeByHost, sin adivinar si hay ambigüedad), un servidor no se aísla a sí mismo y con MUSEDOCK_DISABLE_REMOTE_FENCE=1 (que pone tests/replication_test.php) ninguna orden de aislar ni de reactivar sale hacia otro nodo',
                        'Un master sano ya no se aparta «a mano»: «Promover» (botón, cluster-switch.php promote, API) se rechaza si el master actual responde y manda a «Pasar el mando a…»; --allow-alive para forzarlo. Con el master caído se promueve como siempre',
                        '«Reactivar» un nodo apartado ahora devuelve también MariaDB a escritura si el nodo manda (antes solo PostgreSQL; una réplica sigue en solo lectura)',
                        'Un servicio copiado del master se reiniciaba sin parar (microcortes en Filemon, +4.500 intentos): la copia de configuración ahora comprueba también el script cuando ExecStart lanza python/php/bash/node/perl/ruby y no arranca un servicio al promocionar si le faltan ficheros',
                        'Ficheros con dueño de administración que la réplica no podía leer (500 en picalias, festgate, cineautor) y carpetas de Laravel que no existían en la réplica (mycellup, relaybuild): ver Añadido',
                    ],
                    'added' => [
                        'ClusterGuardService (cluster-worker): reintenta servicios caídos (máx. 3 veces; solo lo que falló, nunca lo que se paró a mano), avisa si no se arreglan (tipo Servicio caído en un nodo, con las últimas líneas del registro) y avisa de PostgreSQL parado con el motivo probable (no lo arranca solo)',
                        'Preparación para tomar el mando (cada 30 min): lsyncd, clave SSH de la copia, IP del master, parámetros de réplica de PostgreSQL entre los dos nodos, servicios caídos y nodos mal registrados. Aviso en el dashboard, tipo Nodo no preparado para tomar el mando y herramienta MCP failover_preflight. Acciones de cluster pg-params y node-readiness',
                        'Guardián de arranque opcional (bin/install-boot-guard.sh, como root): si el nodo era master y otro se promovió después, lo aparta en el arranque, antes de las bases de datos, Caddy y el correo (PostgreSQL de datos en solo lectura desde el primer arranque). Falla siempre abierto y no hace demote; --dry-run en el instalador y en bin/boot-guard.php',
                        'Dueños de los ficheros de cada web (WebPermissionService, bin/web-permissions.php, en todos los nodos): detecta ficheros de httpdocs cuyo dueño no es root ni el usuario de la web. Cada día solo avisa (perm_guard_mode=fix para corregir también); al promocionar corrige siempre, en segundo plano. Cambia solo dueño y grupo, nunca los permisos ni lo de root, y antes guarda la lista anterior en /var/lib/musedock/permisos-<fecha>.txt (--restore la deshace)',
                        'Carpetas de Laravel (--laravel-dirs): en webs con artisan crea storage/framework/{views,sessions,cache/data}, storage/logs y bootstrap/cache con el dueño de la web si faltan; al promocionar',
                        'Prueba de las webs (WebSmokeService, bin/web-smoke.php): portada de cada web contra 127.0.0.1; al promocionar se lanza a los 45 s y un 5xx o sin respuesta avisa con la última línea de error de la web (tipo Webs con error tras un cambio de servidor). Solo lee',
                        'Opciones de la copia en vivo, apagadas por defecto (MCP filesync_options): preserve_acls (rsync -A -X) y keep_empty_dirs (las carpetas de caché/sesiones/vistas/registros llegan vacías). Nada borra datos',
                        'Aviso de servicios propios en bucle de reinicios (más de 20 seguidos, una vez cada 12 h)',
                        'bin/cluster-node-remove.php: quita un nodo duplicado del registro del cluster; por defecto solo simula y enseña qué se ve afectado, --apply lo quita, se niega si hay dominios de correo asignados sin --move-mail-to',
                        'Docs: Vigilancia de nodos y relevos (nombres de servidor genéricos)',
                    ],
                ],
            ],
            [
                'version' => '1.0.370',
                'date' => '2026-10-17',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'El mapa de remitentes se pone al día solo tras actualizar: el cluster-worker (cada minuto, en el master y en cada nodo) cambia únicamente la línea query del mapa instalado, conserva sus credenciales y lo comprueba con postmap; si falla, restaura la copia anterior y no reintenta hasta pasada una hora. Los servidores nuevos lo instalan ya con la consulta nueva. No hay que guardar una política a mano',
                    ],
                ],
            ],
            [
                'version' => '1.0.369',
                'date' => '2026-10-17',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Enviar como un alias desde el buzón que lo recibe: el mapa de remitentes de Postfix sigue los alias concretos (no el catch-all) hasta los buzones finales, así quien recibe en un buzón «master» puede contestar con la dirección a la que escribieron. Mantiene buzón activo, can_send y modo normal; con la lista blanca activa exige también el envío permitido en el dominio del remitente. Se aplica al guardar la política de cualquier buzón o dominio',
                        'MCP mail_sender_map_apply (plan/apply): regenera el mapa de remitentes del servidor (copia del fichero anterior, recarga de Postfix) y lo comprueba con postmap sobre un buzón real; si la prueba falla, restaura sola la copia anterior. Sin root (mcp-stdio con usuario normal) lo dice y no cambia nada',
                        'Ajustes → MCP: pestaña propia «Credenciales pendientes» (con contador), antes dentro de «Token y SSH · Avanzado»; se ve siempre, con aviso si no hay ninguna, y al borrarlas vuelve a esa pestaña',
                        'MCP mail_alias_create admite varios destinos separados por comas (p. ej. webmaster@x.com, master@x.com para dejar copia en el buzón y en otro)',
                    ],
                ],
            ],
            [
                'version' => '1.0.368',
                'date' => '2026-10-17',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'www → sin www con 301 por defecto en los hostings (mejor para el SEO: una sola dirección por web). Los nuevos dominios y alias lo llevan al crearse; la ruta 301 conserva la ruta y los parámetros (https://dominio{ruta})',
                        'bin/www-redirect-apply.php lo aplica a los hostings que ya existían (simulación por defecto, --apply para aplicarlo). Si la web de un dominio ya manda al www (p. ej. WordPress configurado así), se deja con www para no crear un bucle y se apunta en la lista de excepciones',
                        'Ajustes en panel_settings: hosting_www_redirect = 0 lo apaga para todo; hosting_www_keep = dominios que conservan las dos direcciones',
                    ],
                ],
            ],
            [
                'version' => '1.0.365',
                'date' => '2026-10-17',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'Ajustes → Bloqueos Cloudflare: conmutación automática ante bloqueos de IPs de Cloudflare (p. ej. LaLiga en España) para los dominios de hosting del panel. Sondas en conexiones reales prueban cada minuto las IPs de Cloudflare de esos dominios; si una deja de responder desde alguna operadora y el servidor responde directo con certificado válido, se quita la nube naranja solo a los afectados y se vuelve a poner cuando la IP lleva un rato estable en todas las operadoras',
                        'Reglas: solo toca lo que tenía proxy; al volver, solo si el registro sigue como lo dejó (respeta cambios manuales); sin sondas no cambia nada; modos apagado/simulación/automático; solo actúa el panel que manda; excluye solas las cuentas con un MuseDock CMS que ya lo hace',
                        'Las sondas resuelven el DNS desde su país (Cloudflare da IPs distintas según la región) y se vigilan todas; inicio y fin de cada bloqueo por IP y operadora; horas en hora de España y UTC',
                        'Configuración original editable por dominio con la contraseña de administrador, consciente del bloqueo (a «con proxy» durante un bloqueo queda pendiente hasta que acabe)',
                        'API de sondas /api/cf-guard/{targets,report} con token propio (solo se guarda su huella), mismo protocolo que MuseDock CMS: la misma sonda sirve para los dos (API_PREFIX). bin/cf-guard-worker.php cada minuto (cron instalado por update.sh); tipo de aviso «Bloqueos de Cloudflare»; guía en Docs',
                    ],
                ],
            ],
            [
                'version' => '1.0.364',
                'date' => '2026-10-16',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'Fail2Ban para MuseDock CMS: jaulas musedock-cms-login (8 logins o códigos 2FA fallidos en 10 min → 1 h) y musedock-cms-probe (10 sondeos de escáner en 5 min → 24 h), con bloqueo en iptables y en Caddy (funciona detrás de Cloudflare) y bloqueos crecientes por reincidencia',
                        'El CMS anota los eventos en storage/logs/security-events.log con la IP real ya validada (nunca IPs de Cloudflare, privadas ni de loopback) y sin emails ni contraseñas',
                        'update.sh instala las jaulas solo si el CMS está en el servidor (MUSEDOCK_CMS_SECURITY_LOG para otra ruta), crea el fichero de registro con el dueño del CMS y añade su rotación semanal',
                    ],
                ],
            ],
            [
                'version' => '1.0.363',
                'date' => '2026-10-13',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Ajustes → Avisos: «Enviar por» en cada tipo de aviso, con una casilla por canal (correo, Telegram): p. ej. el informe diario de seguridad solo por correo, o el disco lleno solo por Telegram. Sin cambios, todo sale por todos los canales como hasta ahora',
                        'Solo se ofrecen los canales activos y configurados en ese servidor (si no hay ninguno, se indica dónde activarlos); la elección de un canal inactivo se conserva. Se copia a los nodos; desmarcar todos equivale a silenciar; los avisos del relevo siguen saliendo siempre por todos',
                        'MCP alerts_configure: disable_channel / enable_channel (TIPO:canal); alerts_status muestra active_channels y channels_off',
                        'El pie de los avisos por correo indica que se puede elegir el canal; guía de Avisos ampliada',
                        'Guía «Protección de DNS» reescrita con ejemplos genéricos y la sección «¿Hace falta activarla? Por defecto ya es limpio» (el relevo solo mueve los registros A que apuntan a la IP de su propio servidor principal)',
                    ],
                    'fixed' => [
                        'El aviso «Sitio sin conexión» también respeta la elección de canales',
                    ],
                ],
            ],
            [
                'version' => '1.0.362',
                'date' => '2026-10-13',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Protección de DNS (Cloudflare DNS): zonas prohibidas, «solo estas zonas» y registros protegidos (nombre con *, tipos y acciones) para limitar lo que cada servidor puede escribir en Cloudflare aunque su token llegue a todas las zonas. Todo pasa por el filtro (relevo, cambio de rol, MCP, correo, pantalla de DNS, migraciones); leer siempre se puede. Modos: apagada, solo avisar y activa',
                        'No se aceptan reglas que impidan el propio relevo (se comprueban contra el plan de relevo al guardar); si un registro queda protegido más tarde, el relevo lo salta con aviso y mueve el resto',
                        'Guardar pide la contraseña de administrador y se envía a las copias del master; probador de operaciones y lista de los últimos intentos bloqueados o avisados',
                        'MCP dns_guard (solo lectura): reglas y últimos intentos, simulación de una operación y comprobación contra el plan de relevo',
                        'Guía «Protección de DNS» en Docs',
                    ],
                ],
            ],
            [
                'version' => '1.0.361',
                'date' => '2026-10-10',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Conexión MCP directa para ChatGPT, Claude y otros clientes compatibles mediante un subdominio HTTPS dedicado en 443, sin túnel. OAuth obligatorio, registro manual por cliente, callback exacto, PKCE S256, tokens caducables y refresh rotatorio. Credenciales, consentimientos y revocación independientes.',
                            'Filtrado en Caddy con redes oficiales OpenAI/Anthropic y rangos manuales para otros clientes. Actualización validada y bloqueo por caducidad. Solo se publican MCP y OAuth; el panel administrativo, el firewall y el puerto 8444 mantienen sus restricciones.',
                            'Permisos por cliente: `musedock:read`, `musedock:write` y `musedock:dns`. La escritura está desactivada por defecto; requiere lectura, y DNS requiere escritura. Cualquier cambio de ámbitos revoca tokens, consentimientos y solicitudes pendientes. Los conectores deben autorizar de nuevo los ámbitos seleccionados.',
                            'Lista explícita de escritura: crear dominios y buzones de correo, alias y dominios alias, cambiar selector DKIM, crear bases de datos y redirecciones, publicar DNS de correo y crear/modificar registros DNS. No se heredan otras herramientas de escritura ni se reenvían escrituras a nodos.',
                            'Aprobación privada obligatoria de cada operación: `apply=false` devuelve el plan y `apply=true` crea una solicitud de 10 minutos, sin ejecutar. El administrador revisa y confirma en Ajustes → MCP. Se comprueban otra vez los permisos, el consentimiento vigente, la cuenta administradora y el plan antes de ejecutar; un plan cambiado exige una solicitud nueva.',
                            'Solicitudes de un solo uso, sin reintento automático tras un fallo parcial; auditoría de solicitud, aprobación, rechazo y resultado. Se conservan los límites generales del servidor para escritura y DNS. Las contraseñas se generan y se consultan en el panel, sin enviarlas al chat.',
                            'Modalidad alternativa mediante túnel OpenAI, con OAuth y solo lectura, instalador y configuración de servicio independientes. Permanece opcional y necesita su propia configuración.',
                            'Alta manual de hosting o correo con revisión DNS: proveedor, cuenta, nameservers y valores actuales/propuestos; modal de autorización antes de publicar en Cloudflare.',
                            'Hosting: alinear dominio/www por A o por el CNAME configurado; solo correo: conservar la web y revisar MX, SPF, DKIM, DMARC y hostname de correo.',
                            'Casilla opcional para crear también el dominio de correo y su DKIM junto al hosting, con selección y validación del servidor; botón para añadir correo después del alta.',
                            'Preparación TLS en Caddy y comprobación de DNS/HTTPS. Interfaz de adaptadores para incorporar proveedores DNS futuros, independiente de MCP y de los módulos DNS-01.',
                            'Guía pública del producto dentro de Docs: Alta de dominios, DNS y certificados; enlaces en formularios y fichas de hosting/correo.',
                        ],
                        'en' => [
                            'Direct MCP connections over a dedicated HTTPS hostname for ChatGPT, Claude and other clients, with mandatory OAuth, exact callbacks, PKCE and rotating tokens.',
                            'Caddy access filtering with official OpenAI/Anthropic networks and manual ranges; administrative panel and firewall restrictions are preserved.',
                            'Per-client read, write and DNS scopes, with dependencies and revocation when permissions change.',
                            'Explicit allowed write operations for mail domains/mailboxes, aliases, DKIM selectors, databases, redirects and DNS; other write tools and forwarding to nodes are excluded.',
                            'Each write requires a private, expiring request reviewed in Settings > MCP; permissions, consent, administrator and plan are checked again before execution.',
                            'Single-use approvals, auditing and no automatic retry after partial failure. Generated passwords stay in the panel.',
                            'Optional independent OpenAI tunnel with OAuth and read-only access.',
                            'Manual hosting/mail creation with DNS review: provider, account, nameservers and current/proposed values; explicit modal consent before publishing to Cloudflare.',
                            'Hosting aligns domain/www through A records or the configured CNAME; mail-only preserves the website and reviews MX, SPF, DKIM, DMARC and the mail hostname.',
                            'Optional mail-domain and DKIM creation alongside hosting, with mail-server selection and validation; action to add mail after hosting creation.',
                            'Caddy TLS preparation and DNS/HTTPS checks. Zone-provider adapter interface for future DNS providers, independent of MCP and DNS-01 modules.',
                            'Product documentation inside Docs: domain creation, DNS and certificates; links from hosting/mail forms and detail pages.',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Ajustes → MCP organizado en pestañas: conexión directa, túnel OpenAI y token/SSH. Configuración técnica plegada, fichas de permisos, alta de credenciales ChatGPT y clientes independientes.',
                            'Secretos nuevos ocultos inicialmente, botones de copiar y mostrar/ocultar, y cierre que retira las credenciales de la página. Los secretos OAuth siguen mostrándose una sola vez.',
                            'Consentimiento OAuth muestra los ámbitos realmente solicitados y distingue lectura, solicitudes de escritura y DNS. Casillas de permisos con dependencias y revocación por cliente.',
                            'Actualizaciones de rutas Caddy conservan objetos JSON vacíos y rutas de otras webs, usan ETag y evitan recargas si no cambia la configuración.',
                            'Corregido el acceso de cuentas `superadmin` a la configuración del túnel y el guardado de su clave runtime.',
                            'Modal DNS con fondo oscuro y texto legible siguiendo la estética del panel.',
                            'La tabla vuelve a consultar DNS después de publicar y conserva el resultado de la operación.',
                            'La comprobación distingue DNS público alineado de caché local pendiente y un certificado válido de errores HTTP como 403.',
                        ],
                        'en' => [
                            'MCP settings organized into direct connection, OpenAI tunnel and token/SSH tabs, with per-client permissions.',
                            'New credentials are initially hidden and include copy/show controls; OAuth secrets remain visible only once.',
                            'OAuth consent shows requested scopes and distinguishes reading, write requests and DNS.',
                            'Caddy route updates preserve empty JSON objects and unrelated website routes, use ETags and avoid unnecessary reloads.',
                            'Fixed superadmin access to tunnel settings and saving its runtime key.',
                            'DNS confirmation modal uses the panel dark theme with readable text.',
                            'The table refreshes DNS after publication while preserving the operation result.',
                            'Verification distinguishes aligned public DNS from stale local caches, and valid certificates from HTTP errors such as 403.',
                        ],
                    ],
                    'notes' => [
                        'es' => [
                            '280 comprobaciones aisladas del registro OAuth, autorización HTTP, Caddy, separación de clientes, revocación, permisos de escritura y aprobación. Los ejecutores de escritura se simulan: las pruebas no crean buzones/bases ni publican DNS reales.',
                            'Solo se escribe en zonas activas cuya delegación coincide. Confirmaciones de sesión de un solo uso, con caducidad, comprobación de cambios concurrentes y auditoría.',
                            'Ante un fallo se detiene la publicación, se informa del resultado parcial y se intenta restaurar los registros retirados de la sustitución fallida.',
                            '37 comprobaciones backend aisladas y prueba JavaScript del flujo de confirmación; sin modificar DNS reales en las pruebas. Cambios incluidos en la versión 1.0.361.',
                        ],
                        'en' => [
                            '280 isolated OAuth, HTTP, Caddy, client separation, revocation, permission and approval checks; write executors are simulated.',
                            'Writes require active zones with matching delegation. Session-bound, expiring, single-use confirmations include concurrent-change checks and auditing.',
                            'Failures stop publication, report partial results and attempt to restore records removed by the failed replacement.',
                            '37 isolated backend checks and a JavaScript confirmation-flow test; tests do not modify real DNS. Changes included in version 1.0.361.',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.360',
                'date' => '2026-10-10',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Falsa alarma «Réplica parada» por un buzón atrasado: ahora se pide la sincronización de cada buzón en cuanto se atrasa y solo se avisa si 15 min después sigue igual (antes, un intento por hora para todos y aviso a los 5 min)',
                        'El aviso de buzones ya no habla de «bases de datos» ni de «réplica parada desde hace 5 min»: se titula «Buzones sin sincronizar con la pareja»',
                    ],
                ],
            ],
            [
                'version' => '1.0.359',
                'date' => '2026-10-09',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Algunas contraseñas guardadas (p. ej. tokens de los nodos) se descifraban corruptas cuando el IV aleatorio contenía «::» (aviso «IV passed is only 15 bytes long» cada minuto): ahora se corta por posición',
                        'pgsql-sender-login.cf con la línea hosts repetida (Postfix avisaba «overriding earlier entry»): una sola línea, y los servidores instalados se corrigen solos',
                        'Las copias de los mapas pgsql de Postfix (con la contraseña de la base de datos del correo) eran legibles por todos: ahora 600, también las existentes',
                    ],
                ],
            ],
            [
                'version' => '1.0.358',
                'date' => '2026-10-09',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'El recoge-todo de un dominio se quedaba el correo de sus buzones reales (hello@, support@, notify@… acababan en su destino): ahora cada buzón se resuelve a sí mismo y el recoge-todo solo recibe lo que no existe; un alias concreto gana siempre al recoge-todo. Se corrige solo en los servidores instalados',
                        'El contestador automático de los buzones nunca contestaba (vacation restringido a scripts globales en Dovecot): ahora funciona; se corrige solo en los servidores instalados. El script Sieve por defecto se compila como root (error «Read-only file system» en cada correo)',
                        'El contestador se copia a las réplicas de correo y entra en la resincronización completa (antes, tras un relevo, dejaba de contestar)',
                    ],
                ],
            ],
            [
                'version' => '1.0.357',
                'date' => '2026-10-09',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'Aviso «Certificado en bucle de fallo» en los slaves: un dominio que no apunta al slave no avisa mientras espera la copia del certificado del master (falsa alarma al crear un hosting sin Cloudflare); solo avisa si en 6 horas no ha llegado, indicando revisar el certificado del master y la sincronización de certificados',
                        'El aviso ya no dice que un dominio fallando bloquea los certificados de los demás: Let\'s Encrypt limita los fallos por nombre de dominio',
                    ],
                ],
            ],
            [
                'version' => '1.0.356',
                'date' => '2026-10-08',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Cluster → Nodos: tarjeta de la copia de configuración del master por nodo (estado, última pasada) para activarla o desactivarla con contraseña de administrador y una ventana que explica qué hace',
                        'Guía «Copia de configuración del master» en Docs',
                        'Nuevo tipo de nodo «Copia de seguridad» (ficheros al instante y bases por volcados periódicos) en el Dashboard y en la guía de Cambio de rol; antes salía como «Solo copia de ficheros, sin sus bases de datos»',
                    ],
                    'changed' => [
                        'Correo → Dominios: columnas de buzones y alias; al pulsar el número, ventana con sus buzones (correos, sin leer, espacio real, último acceso) y alias (destino, recoge-todo, estado)',
                        'Ficha del dominio de correo: espacio usado real (Dovecot; antes siempre 0 MB) y columna de correos y sin leer; «Último acceso» muestra «—» en vez de «Never» mientras no se registren',
                        'Uso de los buzones guardado (se actualiza cada 30 min o con el botón ↻) en vez de preguntar a Dovecot en cada carga; tarjeta de uso en la ficha del buzón',
                        'Ficha del buzón: «Cambiar contraseña» con botones Generar (segura, 20 caracteres) y Copiar',
                        '«Sin leer» por carpetas: al pulsarlo, ventana con correos y sin leer de cada carpeta (papelera y spam marcados, aviso si hay sin leer en el spam)',
                        'Editar el destino de un alias desde la ficha del dominio (ventana, varios destinos, validación, réplica a los nodos de correo y registro); casilla Activo para pausarlo o desactivar el recoge-todo, con aviso en la misma ventana',
                        'La réplica de correo copia el estado activo/pausado de cada alias (antes los dejaba siempre activos en los nodos)',
                        'WordPress blindados con error 500 tras un cambio de mando: el usuario del hosting se añade como miembro de su propio grupo para que PHP (pool con group = www-data) pueda leer el wp-config.php cerrado',
                        'Borrar varios buzones o alias a la vez (casillas, seleccionar todos) con lista, aviso y contraseña de administrador',
                        'Botón «Webmail» por buzón: abre el webmail con el buzón ya puesto, solo falta la contraseña',
                        'Volver a donde estabas en todo el panel: los enlaces de volver llevan a la última visita de esa página con su pestaña (?tab=, #), y las páginas sin uno tienen una flecha junto al título',
                        'Changelog completo: las versiones publicadas sin entrada (sobre todo 1.0.187-1.0.221 y republicaciones) tienen ahora su descripción',
                    ],
                ],
            ],
            [
                'version' => '1.0.355',
                'date' => '2026-10-08',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Guía «Fail2ban en el cluster» en Docs: jaulas normales y lentas, bloqueos crecientes, qué se copia entre el que manda y sus copias (lista blanca sí, bloqueos no), informe diario y MCP',
                    ],
                    'changed' => [
                        'MCP: config_mirror (sin apply/enable/exclude/include) y fail2ban_manage (sin ip) se pueden consultar en otro nodo con `node`, porque solo miran; lo que cambia algo sigue sin reenviarse',
                    ],
                ],
            ],
            [
                'version' => '1.0.354',
                'date' => '2026-10-08',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'El cluster-worker pone al día la configuración de fail2ban del panel (como update.sh) con prueba previa: el servidor que publica se quedaba con las jaulas viejas',
                        'Las jaulas lentas del correo se ponen al día en los nodos donde están instaladas aunque su ajuste figure apagado (sin activarlas ni borrarlas)',
                    ],
                    'changed' => [
                        'MCP security_attacks: IPs que más lo intentan por jaula',
                    ],
                ],
            ],
            [
                'version' => '1.0.353',
                'date' => '2026-10-08',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Informe diario de seguridad (fail2ban) cada noche por correo y Telegram: bloqueos, intentos e IPs por servidor y jail, uno por cluster (lo manda el master con sus nodos). Activo por defecto, se silencia en Ajustes → Avisos',
                        'fail2ban: bloqueos crecientes (el doble cada reincidencia, hasta 1 semana, contando todas las jaulas; recuerda 30 días) y el bloqueo en Caddy de quien llega por Cloudflare dura lo mismo que el de fail2ban',
                        'Jaulas de fail2ban para ataques lentos (24 h): correo desde 15 fallos (dovecot-slow, postfix-sasl-slow) y WordPress desde 30 (musedock-wordpress-slow); las de correo se actualizan solas',
                        'La lista blanca general de fail2ban del master se une a la de sus copias (copia de configuración; nunca quita nada)',
                        'MCP security_attacks: ataques vistos y bloqueados por fail2ban bajo demanda (1-168 h), con all_nodes en el master',
                    ],
                    'fixed' => [
                        'Falso aviso de cambio externo en el firewall cuando fail2ban crea o quita su cadena f2b-* (p. ej. su primer bloqueo IPv6): ahora se ignora todo lo de fail2ban',
                        'Espacio de los hostings para la copia de ficheros: las medidas locales (du) se hacen una vez por pasada y no una por nodo, al 25 % de un núcleo y cada 30 min por defecto (filesync_disk_scan_interval_seconds)',
                    ],
                ],
            ],
            [
                'version' => '1.0.352',
                'date' => '2026-10-07',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Copia de configuración: las variables de los crontabs de los hostings (MAILTO, PATH, SHELL…) también pasan a la copia; antes solo las tareas, y un MAILTO="" del master no llegaba',
                    ],
                ],
            ],
            [
                'version' => '1.0.351',
                'date' => '2026-10-07',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'MCP mail_mailbox_stats: por buzón, número de correos, sin leer, tamaño, cuota, porcentaje y fecha del último recibido. Sin asuntos, remitentes ni contenido; cada consulta queda registrada en el log',
                    ],
                    'security' => [
                        'La copia de ficheros comprueba la identidad SSH de la otra máquina (accept-new con fichero de huellas propio) en vez de no comprobarla; al emparejar de nuevo un nodo se olvida la huella vieja. lsyncd se regenera solo',
                    ],
                ],
            ],
            [
                'version' => '1.0.350',
                'date' => '2026-10-07',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Fin de los correos «SECURITY information» de sudo cada pocos minutos: Caddy ya no intenta instalar su CA interna en el sistema (install_trust desactivado en caliente y skip_install_trust en el Caddyfile)',
                        'Nombre de envío automático y relé de salida: el DNS inverso de la IP de salida se pregunta a un DNS público y no a /etc/hosts (que puede asociar la IP a otro nombre)',
                    ],
                ],
            ],
            [
                'version' => '1.0.349',
                'date' => '2026-10-07',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Relé de salida (Correo → Antispam): enviar a través de otro servidor (propio o proveedor), varios en orden, modos apagado/siempre/automático (solo si la IP de salida no tiene un DNS inverso que cuadre). Se copia del master a los nodos; transparente para los usuarios; DKIM igual',
                        'Programas de correo por la entrada alternativa: <IP VPN>:10587 y :10465 (copia de submission y smtps, con contraseña obligatoria) y :10993 (IMAP con TLS), con PROXY protocol, solo VPN, con postfix check/doveconf y marcha atrás',
                    ],
                    'fixed' => [
                        'Nombre de envío automático (HELO = DNS inverso): la comprobación de que el DNS inverso apunta de vuelta leía /etc/hosts (nombre de la máquina → 127.0.1.1) y no cuadraba nunca; ahora pregunta a un DNS público',
                    ],
                ],
            ],
            [
                'version' => '1.0.348',
                'date' => '2026-10-07',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Correo entrante por la entrada alternativa: si cae la línea normal y por la alternativa responde el mismo servidor de correo (saludo SMTP comparado), el vigilante de entradas mueve también los nombres de los MX; si no, no los toca (sin rebotes)',
                        'Entrada SMTP con PROXY protocol en <IP de la VPN>:2525 en los nodos que reciben correo, para que un proxy TCP lleve el puerto 25 de otra línea conservando la IP real. Solo VPN (escucha y cortafuegos), con postfix check y marcha atrás',
                    ],
                    'fixed' => [
                        '«Sincronizar Todo» envía también los subdominios de cada hosting (api., portal.…): la copia no los tenía y al tomar el mando daban error 525',
                        'Al importar subdominios del master, la copia ya no borra los que el master no tenga: solo lo apunta en el registro',
                    ],
                ],
            ],
            [
                'version' => '1.0.347',
                'date' => '2026-10-07',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Sitio sin conexión con las webs a salvo: si el que manda tiene Internet y una copia deja de responder junto con todos sus vecinos (p. ej. la oficina sin Internet), llega un único aviso informativo (sin sonido en Telegram) y otro al volver; los avisos de nodo caído, réplica, ficheros, correo y testigos de esas máquinas quedan en el registro sin enviarse (también los de recuperación de los 10 min siguientes). Si responde algún vecino, o el afectado es el que manda, aviso normal. Se puede silenciar en Ajustes → Avisos',
                        'Pasados 10 min desde la vuelta, lo que siga roto (réplica, buzones, lsyncd, nodo de correo, testigos) avisa de forma normal, con sonido: se borran las marcas de «ya avisado» que se pusieron durante el silencio. Si una máquina sigue caída aunque su sitio ya responda, se dice y su aviso de nodo caído empieza desde cero',
                    ],
                    'fixed' => [
                        'Subdominios de un hosting (api., portal.…) sin ruta en Caddy tras un cambio de mando (error 525 con proxy): la reparación automática de rutas ahora también los repone',
                    ],
                    'changed' => [
                        '«Failover: servidores con warnings» tiene tipo (nodo caído): se puede silenciar y respeta el modo mantenimiento',
                        '«Réplica recuperada» dice qué se arregló con palabras («réplica de buzones de correo», «PostgreSQL main») y no con claves internas',
                    ],
                ],
            ],
            [
                'version' => '1.0.346',
                'date' => '2026-10-07',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'es' => ['Pasar el mando: TTL a 60 s antes de apartarse (con las webs funcionando), reenvio de visitas del servidor viejo al nuevo mientras caducan las caches, y DNS solo en las zonas que cambian (de ~84 s a segundos)'],
                        'en' => ['Planned handover: TTL lowered to 60 s before fencing (sites still up), old server forwards visitors to the new one while caches expire, and DNS only in the zones that change (from ~84 s to seconds)'],
                    ],
                    'fixed' => [
                        'es' => ['Aviso de buzones atrasados en falso en la copia: antes de avisar se pide una sincronizacion completa de esos buzones y solo se avisa si siguen atrasados'],
                        'en' => ['False stale-mailbox alert on the replica: a full sync of those mailboxes is requested first and only reported if still behind'],
                    ],
                ],
            ],
            [
                'version' => '1.0.345',
                'date' => '2026-10-07',
                'badge' => 'danger',
                'changes' => [
                    'fixed' => [
                        'es' => ['La replica de buzones no replicaba lo recibido ni lo borrado: el drop-in de replicacion se cargaba despues de los bloques imap/lmtp (ahora 05-musedock-replication.conf)', 'El replicador intentaba copiar usuarios del sistema (auth-system): desactivado, solo buzones virtuales; nodos existentes reparados solos con validacion y vuelta atras'],
                        'en' => ['Mailbox replication did not replicate incoming or deleted mail: the replication drop-in loaded after the imap/lmtp blocks (now 05-musedock-replication.conf)', 'The replicator tried to sync system users (auth-system): disabled, virtual mailboxes only; existing nodes fixed automatically with validation and rollback'],
                    ],
                    'added' => [
                        'es' => ['Aviso si un buzon lleva mas de 26 h sin sincronizar con la pareja', 'Pasar el mando sincroniza los buzones antes de cambiar; si falla, no cambia'],
                        'en' => ['Alert when a mailbox has not synced with its partner for over 26 h', 'Planned handover syncs mailboxes before switching; aborts if it fails'],
                    ],
                ],
            ],
            [
                'version' => '1.0.344',
                'date' => '2026-10-07',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'Republicación de 1.0.343 sin cambios.',
                    ],
                ],
            ],
            [
                'version' => '1.0.343',
                'date' => '2026-10-07',
                'badge' => 'warning',
                'changes' => [
                    'added' => [
                        'es' => ['Reparacion automatica de replicas PostgreSQL y MariaDB rotas con el principal sano (p. ej. principal vuelto con un disco mas antiguo), sin borrar nada: PG aparta los datos antiguos, MariaDB guarda antes una copia completa; un intento cada 6 h, con avisos'],
                        'en' => ['Automatic repair of broken PostgreSQL and MariaDB replicas while the primary is healthy (e.g. primary back with an older disk), deleting nothing: PG moves old data aside, MariaDB dumps the replica first; one attempt every 6 h, with alerts'],
                    ],
                    'fixed' => [
                        'es' => ['lsyncd ya no borra en la copia al arrancar lo que no tenga el origen (delete = "running"): un principal vuelto con un disco antiguo no borra los ficheros del ultimo minuto'],
                        'en' => ['lsyncd no longer deletes on the copy at startup what the source lacks (delete = "running"): a primary back with an older disk no longer wipes the last minute of files'],
                    ],
                ],
            ],
            [
                'version' => '1.0.342',
                'date' => '2026-10-07',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => ['Relevo abortado avisaba cada minuto durante la caida de una linea: si el principal responde por su entrada alternativa ya no se evalua el relevo, y los avisos de abortado salen una vez por caida (como mucho cada hora)'],
                        'en' => ['Aborted failover alerted every minute while one line was down: if the primary answers on its alternate entry failover is no longer evaluated, and abort alerts go out once per outage (at most hourly)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.341',
                'date' => '2026-10-07',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['Nombre de esta maquina (hostname) editable en Ajustes > Servidor, tambien en slaves: hostnamectl, /etc/hosts a juego y cloud-init para que se conserve; sugiere el DNS inverso'],
                        'en' => ['Machine name (hostname) editable in Settings > Server, also on slaves: hostnamectl, matching /etc/hosts and cloud-init so it persists; suggests the reverse DNS'],
                    ],
                    'changed' => [
                        'es' => ['Zona horaria de la maquina: explicado que cambia la hora de todo el servidor y con confirmacion'],
                        'en' => ['Machine timezone: explained that it changes the whole server clock, with confirmation'],
                    ],
                ],
            ],
            [
                'version' => '1.0.340',
                'date' => '2026-10-07',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => ['Una copia sin salida a Internet ya no se promueve sola cuando no responde ningun testigo (el aislado era ella): evita dos masters al volver la red'],
                        'en' => ['A replica without Internet access no longer promotes itself when no witness answers (it was the isolated one): avoids two masters when the network returns'],
                    ],
                ],
            ],
            [
                'version' => '1.0.339',
                'date' => '2026-10-07',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'MCP failover_tune: ajustar los vecinos de cada servidor y los tiempos de detección.',
                    ],
                ],
            ],
            [
                'version' => '1.0.338',
                'date' => '2026-10-07',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Cada servidor del relevo tiene sus propios vecinos (comprobaciones del mismo sitio), que viajan con él si se invierten los papeles; columna «Vecinos» en Failover.',
                    ],
                ],
            ],
            [
                'version' => '1.0.337',
                'date' => '2026-10-07',
                'badge' => 'warning',
                'changes' => [
                    'added' => [
                        'es' => ['Vecinos de cada servidor del relevo (comprobaciones del mismo sitio por servidor): el relevo mira los del servidor caido, valen igual si los papeles se invierten entre sitios', 'MCP failover_tune: ajusta vecinos y tiempos de deteccion con plan y propagacion a los slaves'],
                        'en' => ['Per-server neighbours for failover (same-site probes): failover checks those of the server that went down, so they work when roles swap between sites', 'MCP failover_tune: tunes neighbours and detection timings with a plan and propagation to slaves'],
                    ],
                    'changed' => [
                        'es' => ['Configuracion de Failover en tarjetas separadas con su Guardar (modo, DNS, deteccion de caidas; avanzadas plegadas)', 'Acciones de emergencia explicadas: para un cambio planificado, Pasar el mando a...; se quita el aviso obsoleto de lsyncd'],
                        'en' => ['Failover settings split into separate cards with their own Save (mode, DNS, failure detection; advanced ones collapsed)', 'Emergency actions explained: for a planned switch use Hand over to...; removed outdated lsyncd warning'],
                    ],
                    'fixed' => [
                        'es' => ['Botones de la pantalla de Failover con spinner y mensaje de error en vez de quedarse en silencio', 'El token de los servidores remotos de caddy-l4 ya no se envia a la pagina'],
                        'en' => ['Failover page buttons show a spinner and an error message instead of failing silently', 'caddy-l4 remote source tokens are no longer sent to the page'],
                    ],
                ],
            ],
            [
                'version' => '1.0.336',
                'date' => '2026-10-06',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'es' => ['Relay privado de reserva: escucha en la IP propia del nodo en la VPN y en 127.0.0.1, y arranca cuando el nodo manda sin necesitar la IP flotante del master (las reservas instaladas se pasan solas)'],
                        'en' => ['Private relay standby: listens on the node\'s own VPN IP and 127.0.0.1 and starts when the node is primary without needing the master\'s floating IP (existing standbys migrate automatically)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.335',
                'date' => '2026-10-06',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => ['El antiguo master, al pasar a copia, seguia ejecutando los crons de sus webs contra la base de solo lectura: ahora las tareas del crontab de un hosting que tambien tiene el master se apagan en el slave y se encienden al promover (root, cron.d y tareas de la maquina no se tocan)'],
                        'en' => ['The former master kept running its sites\' crons against the read-only DB after becoming a copy: hosting crontab jobs that the master also has are now turned off on the slave and back on at promotion (root, cron.d and machine jobs untouched)'],
                    ],
                    'changed' => [
                        'es' => ['Avisos por correo al administrador tambien en HTML (junto al texto): servidor, asunto, texto y pie; puntuan mejor en los filtros de spam', 'Pruebas de aviso con texto completo (que servidor, por donde ha salido) en vez de una sola linea; la del MCP ya no repite el servidor en el asunto'],
                        'en' => ['Admin alert emails now also in HTML (alongside plain text): server, subject, body and footer; better spam-filter scores', 'Test alerts with full text (which server, which route) instead of one line; the MCP test no longer repeats the server in the subject'],
                    ],
                ],
            ],
            [
                'version' => '1.0.334',
                'date' => '2026-10-06',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['witness.php export-key: dar de alta en otro panel un testigo que este ya tiene sin ver la clave (solo sale por tuberia hacia witness.php add)'],
                        'en' => ['witness.php export-key: register on another panel a witness this one already has without seeing the key (pipe-only into witness.php add)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.333',
                'date' => '2026-10-06',
                'badge' => 'warning',
                'changes' => [
                    'added' => [
                        'es' => ['Certificados de Caddy copiados del master al nodo de relevo cada 6 h (solo si cambian): al tomar el mando ya los tiene y no hay minutos de error de certificado; nunca sustituye uno por otro que caduque antes. A mano: cluster-switch certs-sync'],
                        'en' => ['Caddy certificates copied from the master to the failover node every 6 h (only when changed): on takeover they are already there, no minutes of certificate errors; never replaced by one expiring sooner. Manual: cluster-switch certs-sync'],
                    ],
                    'fixed' => [
                        'es' => ['La reposicion de rutas de hostings ya no crea en un slave la ruta de una web que el master sirve desde su Caddyfile (quedan aparte hasta el relevo)', 'Si la API de Caddy no responde, la comprobacion de rutas no bloquea al worker (limite de 5 s)', 'El reparador de Caddy fallaba al arrancar sin el puerto del panel: creaba el servidor del panel con tls_connection_policies [[]] en vez de [{}]; ahora solo las pone si faltan o no son validas'],
                        'en' => ['Hosting route restore no longer creates, on a slave, a route for a site the master serves from its Caddyfile (kept aside until failover)', 'If the Caddy API hangs, the route check no longer blocks the worker (5 s limit)', 'Caddy repair failed on start when nothing listened on the panel port: it created the panel server with tls_connection_policies [[]] instead of [{}]; now only set when missing or invalid'],
                    ],
                ],
            ],
            [
                'version' => '1.0.332',
                'date' => '2026-10-06',
                'badge' => 'warning',
                'changes' => [
                    'added' => [
                        'es' => ['Relay privado: envio autenticado tambien en 127.0.0.1:587, para que una app en el mismo servidor funcione igual en el que manda y en su relevo sin depender de la IP flotante'],
                        'en' => ['Private relay: authenticated submission also on 127.0.0.1:587, so an app on the same server works the same on the primary and its failover without relying on the floating IP'],
                    ],
                    'fixed' => [
                        'es' => ['Webs de hostings que se quedaban sin servir ni certificado tras reiniciar o recargar Caddy: el panel repone las rutas que falten (al arrancar Caddy, al actualizar y cada 10 min) sin tocar las que existen', 'Caddy arranca con --resume en todos los nodos (los montados sin install.sh no lo tenian); se aplica en el proximo arranque, sin reiniciar', 'Vaciar el historico del relay ahora vacia de verdad la tabla desde ese momento (lo anterior sigue en la BD, con enlace para verlo)', 'Tarjeta del cluster: el relevo de un relay privado muestra su reserva del relay en vez de "no lleva correo"', 'Backups de BD: "Cleanup" pasa a "Ordenar lista" con confirmacion que explica que nunca borra archivos'],
                        'en' => ['Hosting sites left without routes or certificates after a Caddy restart or reload: the panel restores missing routes (on Caddy start, on update and every 10 min) without touching existing ones', 'Caddy starts with --resume on every node (nodes not set up with install.sh lacked it); applies on next start, no restart', 'Clearing the relay history now really empties the table from that moment (older events stay in the DB, link to show them)', 'Cluster card: failover node of a private relay shows its relay standby state instead of "no mail"', 'Database backups: "Cleanup" renamed to "Tidy list" with a confirmation explaining it never deletes files'],
                    ],
                ],
            ],
            [
                'version' => '1.0.331',
                'date' => '2026-10-06',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['Relay privado de reserva en el servidor de relevo: se instala parado (cluster-switch relay-standby), recibe dominios con DKIM y usuarios SMTP cada 5 min por el canal del cluster y arranca solo cuando ese nodo manda y tiene la IP flotante'],
                        'en' => ['Private relay standby on the failover server: installed stopped (cluster-switch relay-standby), receives domains with DKIM and SMTP users every 5 min over the cluster channel and starts only when that node is primary and holds the floating IP'],
                    ],
                ],
            ],
            [
                'version' => '1.0.330',
                'date' => '2026-10-06',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['Textos personalizables de los correos a clientes del portal (invitacion y cambio de contrasena) con {nombre} y {empresa}; "Nombre de tu empresa" con explicacion clara'],
                        'en' => ['Customizable texts for portal customer emails (invitation and password reset) with {nombre} and {empresa}; clearer "company name" setting'],
                    ],
                    'changed' => [
                        'es' => ['Traer cuentas de Cloudflare de otro nodo con la ventana del panel (espera, lista, confirmacion y resultado)'],
                        'en' => ['Pull Cloudflare accounts from another node with the panel dialog (wait, list, confirmation and result)'],
                    ],
                    'fixed' => [
                        'es' => ['Tope diario de avisos vacio o 0 = 25 (antes quedaba en 5)'],
                        'en' => ['Empty or 0 daily alert cap = 25 (was 5)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.329',
                'date' => '2026-10-06',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Instalar caddy-l4 no hacia nada (faltaba el token CSRF); ahora con progreso y motivo del fallo. Igual en Probar fuentes remotas', 'En una copia, Cluster > Configuracion salia vacia', 'Una copia que pide la configuracion del relevo ya no pierde sus cuentas de Cloudflare si el principal no tiene'],
                        'en' => ['Install caddy-l4 did nothing (missing CSRF token); now with progress and failure reason. Same for remote sources test', 'On a replica, Cluster > Configuration was empty', 'A replica pulling failover config no longer loses its Cloudflare accounts when the primary has none'],
                    ],
                    'added' => [
                        'es' => ['Traer cuentas de Cloudflare de otro nodo por el canal del cluster', 'Enlace directo a las cuentas y tokens desde Cloudflare DNS', 'Botones de copiar en Notificaciones (Chat ID, usuarios y contrasenas SMTP)'],
                        'en' => ['Pull Cloudflare accounts from another node over the cluster channel', 'Direct link to accounts and tokens from Cloudflare DNS', 'Copy buttons in Notifications (Chat ID, SMTP users and passwords)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.328',
                'date' => '2026-10-06',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['Token de Telegram oculto con botones de ver y copiar', 'Docs: Notificaciones (correo, SMTP de reserva y bot de Telegram paso a paso, persona o grupo, y que puede hacer otra persona con el bot)'],
                        'en' => ['Telegram token masked with show and copy buttons', 'Docs: Notifications (mail, backup SMTP and Telegram bot step by step, person or group, and what others can do with the bot)'],
                    ],
                    'fixed' => [
                        'es' => ['Pruebas de correo y Telegram con lo escrito en el formulario (sin guardar), correo principal y secundario por separado y motivo real del fallo'],
                        'en' => ['Mail and Telegram tests use the form values (unsaved), primary and secondary SMTP separately, with the real failure reason'],
                    ],
                ],
            ],
            [
                'version' => '1.0.327',
                'date' => '2026-10-06',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'Republicación de 1.0.326 sin cambios.',
                    ],
                ],
            ],
            [
                'version' => '1.0.326',
                'date' => '2026-10-06',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['El envio SMTP del panel se presenta con un nombre real del servidor (antes "musedock-panel", senal de spam en las cabeceras)'],
                        'en' => ['Panel SMTP sending now uses a real hostname in EHLO (was "musedock-panel", a spam signal in headers)'],
                    ],
                    'added' => [
                        'es' => ['Correos a clientes (invitacion y cambio de contrasena del portal) en HTML con marca y boton, mas version texto', 'Marca en los correos a clientes (Ajustes > Notificaciones)', 'Servidor SMTP secundario opcional en Ajustes > Notificaciones (se usa si el principal falla)'],
                        'en' => ['Customer emails (portal invitation and password reset) in HTML with brand and button, plus text version', 'Brand name for customer emails (Settings > Notifications)', 'Optional secondary SMTP server in Settings > Notifications (used when the primary fails)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.325',
                'date' => '2026-10-06',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Invitaciones y Reset password del portal no llegaban: salian con mail() por el Postfix local y un remitente sin SPF/DKIM; ahora por el SMTP de avisos del panel (principal y secundario)'],
                        'en' => ['Portal invitations and password resets were not delivered: sent with mail() via local Postfix from an unauthenticated sender; now via the panel notification SMTP (primary and secondary)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.324',
                'date' => '2026-10-06',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Reset password / Invitar al portal en la ficha del cliente no hacian nada (script roto desde la 1.0.319)'],
                        'en' => ['Reset password / portal invite on the customer page did nothing (broken script since 1.0.319)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.323',
                'date' => '2026-10-05',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Monitor: los avisos de CPU, RAM, disco, red y GPU se cierran solos cuando el problema lleva 15 min sin repetirse o se silencio'],
                        'en' => ['Monitor: CPU, RAM, disk, network and GPU alerts auto-acknowledge after 15 min without firing or when silenced'],
                    ],
                    'added' => [
                        'es' => ['Avisos: ocultar un tipo tambien del monitor (ni se apunta), en todos los servidores o en uno; MCP alerts_configure hide/unhide'],
                        'en' => ['Alerts: hide a type from the monitor too (not recorded), on all servers or one; MCP alerts_configure hide/unhide'],
                    ],
                ],
            ],
            [
                'version' => '1.0.322',
                'date' => '2026-10-05',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['Correo: nombre de envio (smtp_helo_name) por servidor y comprobacion de DNS inverso (IP, PTR que apunta de vuelta y nombre de Postfix), con consejo de que falta'],
                        'en' => ['Mail: per-server sending name (smtp_helo_name) and reverse DNS check (IP, PTR pointing back and Postfix name) with advice'],
                    ],
                    'changed' => [
                        'es' => ['Eliminar cliente: el boton abre una ventana de confirmacion con la contrasena del administrador', 'Los cambios de clientes llegan a las copias al momento (antes hasta 5 min) y un cliente eliminado en el principal se elimina tambien en las copias si alli no tiene nada vinculado', 'A quien pertenece cada dominio de correo tambien se copia entre servidores (antes solo los hostings)'],
                        'en' => ['Delete customer: the button opens a confirmation dialog asking for the admin password', 'Customer changes reach replicas immediately (was up to 5 min) and a customer deleted on the primary is deleted on replicas too when nothing is linked there', 'Mail domain ownership is now copied between servers too (before only hostings)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.321',
                'date' => '2026-10-05',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['Eliminar un cliente desde su ficha: solo sin hostings ni dominios de correo y con la contrasena del administrador', 'Buscador al vincular hostings y dominios de correo ya creados'],
                        'en' => ['Delete a customer from its page: only without hostings or mail domains and with the admin password', 'Search box when linking existing hostings and mail domains'],
                    ],
                ],
            ],
            [
                'version' => '1.0.320',
                'date' => '2026-10-05',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Cambiar el correo de un cliente en el principal lo hacia volver duplicado desde otro nodo: identificador estable de cliente (uid) que viaja entre nodos; se reconoce primero por uid y un cliente recibido del principal ya nunca cuenta como propio de la copia'],
                        'en' => ['Changing a customer email on the primary made it come back duplicated from another node: stable customer id (uid) shared across nodes; matched by uid first, and a customer received from the primary never counts as replica-owned again'],
                    ],
                ],
            ],
            [
                'version' => '1.0.319',
                'date' => '2026-10-05',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Reset password / Invitar al portal en la ficha del cliente daba "Token CSRF invalido": el token va siempre en la pagina'],
                        'en' => ['Reset password / portal invite on the customer page failed with "invalid CSRF token": the token is now always on the page'],
                    ],
                    'added' => [
                        'es' => ['Ficha del cliente: vincular y desvincular hostings y dominios de correo ya creados (solo en el que manda); "Nuevo hosting" en vez de "New Account"', 'Bloquear / permitir el acceso de un cliente al portal sin borrar su contrasena (anula enlaces pendientes)', 'Limpieza nocturna de sesiones de PHP caducadas en sessions/ de cada hosting (solo sess_* de mas de 24 h) y boton "Sesiones caducadas" con recuento previo en Hosting Accounts'],
                        'en' => ['Customer page: link and unlink existing hostings and mail domains (active server only); "New hosting" instead of "New Account"', 'Block / allow a customer portal access without deleting the password (cancels pending links)', 'Nightly cleanup of expired PHP sessions in each hosting sessions/ (only sess_* older than 24 h) and "Expired sessions" button with a preview in Hosting Accounts'],
                    ],
                ],
            ],
            [
                'version' => '1.0.318',
                'date' => '2026-10-05',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['update.sh: "Generated Caddyfile failed validation" en servidores con certificados por DNS de Cloudflare (validaba sin el token del servicio de Caddy); ahora valida con su entorno y no reinicia Caddy si el Caddyfile no cambia', 'Nodos registrados como "Antiguo master (IP)" en un cambio de rol reciben su nombre de maquina en cuanto contestan'],
                        'en' => ['update.sh: "Generated Caddyfile failed validation" on servers using Cloudflare DNS certificates (validated without the Caddy service token); now validates with its environment and skips the Caddy restart when unchanged', 'Nodes registered as "Antiguo master (IP)" during a role switch get their machine name once they answer'],
                    ],
                ],
            ],
            [
                'version' => '1.0.317',
                'date' => '2026-10-05',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['En una copia ya no se puede invitar, reiniciar la contrasena del portal ni revocar el acceso de un cliente (se perdia y el enlace no valia): se gestiona en el servidor que manda; aviso en Customers'],
                        'en' => ['Replicas can no longer invite, reset portal password or revoke a customer (it was lost and the link did not work): managed on the active server; notice in Customers'],
                    ],
                ],
            ],
            [
                'version' => '1.0.316',
                'date' => '2026-10-05',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Clientes creados en el principal anterior se perdian tras un cambio de rol: el principal recupera cada 30 min los clientes nacidos en otros nodos y sus hostings (solo anade, nunca borra); boton "Traer clientes de otros servidores" con confirmacion en Customers'],
                        'en' => ['Customers created on the previous primary were lost after a role switch: the primary now recovers customers born on other nodes and their hostings every 30 min (add-only); "Bring customers from other servers" button with confirmation in Customers'],
                    ],
                    'added' => [
                        'es' => ['Cluster > Archivos: botones Espejo 100 %, Espejo de codigo y Valores por defecto para las exclusiones', 'Hosting Accounts: Estado replica abre un desglose de GB (todo, excluido, esperado, real) y explica Sobran/Faltan', 'Portal de clientes: cuanto dura "Mantener la sesion iniciada" (Ajustes > Portal Clientes > Apariencia; 30 dias por defecto, o sin caducidad). Sin marcarla, la sesion se cierra al cerrar el navegador o tras 30 min sin actividad', 'Portal de clientes: favicon propio (SVG, PNG o ICO hasta 64 KB, validado por su contenido), copiado a las replicas'],
                        'en' => ['Cluster > Files: 100% mirror, code mirror and factory defaults presets for exclusions', 'Hosting Accounts: replica status opens a GB breakdown (all, excluded, expected, actual) explaining surplus/missing', 'Customer portal: how long "Keep me signed in" lasts (Settings > Customer Portal > Appearance; 30 days by default, or no expiry). Unchecked, the session ends when the browser closes or after 30 min idle', 'Customer portal: custom favicon (SVG, PNG or ICO up to 64 KB, content-validated), copied to replicas'],
                    ],
                ],
            ],
            [
                'version' => '1.0.315',
                'date' => '2026-10-05',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['"Renovar ahora" de la licencia del portal decia "Cannot reach license server" ante cualquier error; ahora muestra el motivo real y, si la licencia esta transferida o en otro servidor, la activa aqui con su clave'],
                        'en' => ['Portal license "Renew now" showed "Cannot reach license server" for any error; now shows the real reason and, if the license was transferred or bound elsewhere, activates it here with its key'],
                    ],
                ],
            ],
            [
                'version' => '1.0.314',
                'date' => '2026-10-05',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['La licencia del portal sigue al servidor que manda: identificador del cluster compartido y renovacion automatica en el principal; tras un relevo pasa sola al nuevo servidor (servidor de licencias 0.2.4). Solo hay que transferirla una vez'],
                        'en' => ['Portal license follows the active server: shared cluster id and automatic renewal on the primary; after a failover it moves to the new server by itself (license server 0.2.4). Only one manual transfer needed'],
                    ],
                ],
            ],
            [
                'version' => '1.0.313',
                'date' => '2026-10-05',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Abrir un enlace del panel desde un correo mandaba al login y cerraba la sesion (cookie SameSite=Strict); ahora Lax y, tras entrar, se vuelve a la pagina pedida', 'La pagina publica "Portal no activado" ya no muestra la direccion ni el puerto del panel: "Portal temporalmente no disponible" en espanol o ingles segun el navegador', 'Pestanas del portal: la activa se ve como pestana seleccionada'],
                        'en' => ['Opening a panel link from an email sent you to login and dropped the session (SameSite=Strict cookie); now Lax and after login you return to the requested page', 'The public "Portal not activated" page no longer shows the panel address and port: neutral page in Spanish or English by browser language', 'Portal sub-tabs: the active one looks selected'],
                    ],
                    'added' => [
                        'es' => ['"Mantener la sesion iniciada" en el login; duracion en Ajustes > Seguridad (1 dia a 1 año o sin caducidad, 30 dias por defecto)', 'Licencia del portal desde Ajustes > Portal Clientes: activar la clave en este servidor sin reinstalar (tras transferirla) y renovar ahora', 'Aviso por correo de la licencia del portal: caduca en 14/7/3/1 dias, periodo de gracia y caducada (tipo license)'],
                        'en' => ['"Keep me signed in" on login; duration in Settings > Security (1 day to 1 year or no expiry, 30 days by default)', 'Portal license from Settings > Customer Portal: activate the key on this server without reinstalling (after a transfer) and renew now', 'Email alert for the portal license: expires in 14/7/3/1 days, grace period and expired (type license)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.312',
                'date' => '2026-10-05',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['Vigilante de cambios del sistema (posible intruso), en todos los nodos cada 10 min: avisa una vez de carpetas nuevas en /opt, /srv, /var/www y /etc (no de paquetes), carpetas de /var/www/vhosts que no son de ningun hosting, servicios systemd, tareas cron, programas de /usr/local, claves SSH autorizadas (dice cual) y ejecutables en /tmp, /var/tmp y /dev/shm. Tipo de aviso system_changes; rutas a ignorar en Avisos o MCP alerts_configure ignore_system_paths; Docs > Avisos', 'Carpetas sin copia al servidor de relevo: tambien /var/www fuera de vhosts (aviso, sync-add/sync-local y MCP filesync_extra_paths)'],
                        'en' => ['System change watch (possible intruder) on every node every 10 min: warns once about new folders in /opt, /srv, /var/www and /etc (not from packages), /var/www/vhosts folders that belong to no hosting, systemd units, cron jobs, /usr/local programs, authorized SSH keys (names which) and executables in /tmp, /var/tmp and /dev/shm. Alert type system_changes; ignore paths in Alerts or MCP alerts_configure ignore_system_paths', 'Folders not copied to the failover server: also /var/www outside vhosts (alert, sync-add/sync-local and MCP filesync_extra_paths)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.311',
                'date' => '2026-10-05',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'Republicación de 1.0.310 sin cambios.',
                    ],
                ],
            ],
            [
                'version' => '1.0.310',
                'date' => '2026-10-05',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Portal de clientes en el puerto 443 daba error 502: la ruta de Caddy apuntaba al puerto publico + 1 (444) en vez de al del proceso del portal (8447). Se corrige sola al actualizar', 'Direccion del portal: 443 por defecto y campos bloqueados con candado una vez guardada (pulsar Editar para cambiarla)'],
                        'en' => ['Customer portal on port 443 returned 502: the Caddy route pointed to public port + 1 (444) instead of the portal process port (8447); self-heals after update', 'Portal address: 443 by default and fields locked once saved (click Edit to change)'],
                    ],
                    'added' => [
                        'es' => ['Aviso de carpetas de apps sin copia al servidor de relevo: cada 30 min el master revisa /opt y /srv y avisa (una vez por cambio) de las que no se copian ni estan marcadas como propias de la maquina. Nuevas ordenes cluster-switch sync-status, sync-add (con --apply) y sync-local/sync-unlocal; MCP filesync_extra_paths devuelve unsynced y acepta local_paths; nota en Cluster > Archivos y en Docs > Sync de archivos'],
                        'en' => ['Alert for app folders not copied to the failover server: every 30 min the master checks /opt and /srv and warns (once per change) about folders neither synced nor marked as machine-local. New cluster-switch commands sync-status, sync-add (--apply) and sync-local/sync-unlocal; MCP filesync_extra_paths returns unsynced and accepts local_paths; notice in Cluster > Files and in the sync docs'],
                    ],
                ],
            ],
            [
                'version' => '1.0.309',
                'date' => '2026-10-05',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Avisos de replica parada y nodo caido: esperan a que la caida dure (5 min), dan un diagnostico (VPN, panel, base de datos, internet, testigos) y el de recuperacion dice cuanto duro', 'Modo mantenimiento: durante un trabajo programado no se envian avisos de "algo no responde" (Avisos o MCP maintenance_minutes)', 'Instalaciones de clientes: la cuenta de Let\'s Encrypt ya no usa admin@musedock.com ni CardDAV propone dav.musedock.com (se usan los datos del propio panel)', 'Relevo: comprobaciones del mismo sitio del principal; si el sitio responde (una sola maquina caida, p. ej. HA de Proxmox recuperandola) la replica espera mas antes de tomar el mando', 'La comprobacion de certificados en bucle se ejecutaba cada minuto en vez de cada 30', 'Las reglas de avisos llegan en cascada a las copias que cuelgan de otra copia (p. ej. Nitro de mortadelo)', 'Controles de hardening aceptados por servidor (nitro:Titulo)', 'Ficheros secretos (.env, wp-config.php) legibles por otros hostings: bin/secure-secrets.php los cierra (600, o root+grupo propio 640 en strict)', 'Blindar WordPress strict ya no deja wp-config.php con grupo www-data ni depende de ACL', 'Portal de clientes en el relevo: nombre publico propio (Ajustes > Portal Clientes), encendido solo en el servidor que manda (servicio + ruta de Caddy) y apagado en las copias; las copias reciben del principal los clientes y a quien pertenece cada hosting', 'Apoyo al portal (fase 4): contrasena nueva de una base (DatabaseService::changePassword), aviso por correo al cliente (NotificationService::sendToAddress), pantallas de modulos en el panel (View::renderFile, tickets en /portal-admin/tickets) y tickets copiados a las replicas'],
                        'en' => ['ACME failure-loop check ran every minute instead of every 30', 'Customer portal in failover: own public hostname, served only by the active node (service + Caddy route) and stopped on replicas; replicas receive customers and hosting ownership from the primary', 'Customer portal phase 4 support: database password reset, customer email notice, module screens inside the panel (portal tickets) and tickets copied to replicas'],
                    ],
                    'security' => [
                        'es' => [
                            'CRITICO: rutas acabadas en .png/.css/.js se saltaban el login y mostraban paginas del panel; ahora solo los ficheros reales de public/',
                            'Sesiones: cookie Secure detras de Caddy, caducidad por inactividad, admin desactivado pierde el acceso en 1 minuto',
                            'Login: limite de intentos por usuario, MFA se anula tras 5 errores, log de acceso sin lineas falsificables',
                            'WordPress: el filtro fail2ban solo cree Cf-Connecting-Ip si viene de Cloudflare (copiar el filtro y recargar la jaula); wp-harden ban rechaza IPs locales y de Cloudflare; el analisis detecta PHP dentro de imagenes',
                            'API cluster/federacion: backup_name con .. ya no borra storage/, salto de ruta bloqueado, token de peer federado ya no vale para el cluster, freno de tokens erroneos, secretos enmascarados en panel_log',
                            'Federacion y hostings: inyeccion de comandos con contrasenas MySQL y borrado en rollback corregidos; validacion de dominio, usuario y rutas al crear o importar hostings',
                            'Gestor de ficheros y portal: la subida ya no sigue enlaces simbolicos fuera del hosting',
                            'Migracion por URL solo a IP publica, hosts SSH con guion rechazados; XSS en botones (View::js) y CSP minima',
                            'Clave SSH de federacion: federation-ssh-guard sustituye a la regex de shell (rsync; cmd daba root); las claves ya instaladas se migran a mano',
                            'Contrasenas fuera de la linea de comandos (migraciones, copias de BD, replica, correo, webmail, carddav): entorno, stdin o ficheros 0600',
                            'Visor y vaciado de logs: en /var/www/vhosts solo carpetas logs, nunca .env ni wp-config',
                            'XSS: unos 70 onclick/onsubmit mas pasan a View::js() en 20 vistas',
                        ],
                        'en' => [
                            'CRITICAL: paths ending in .png/.css/.js bypassed login and served panel pages; now only real files in public/',
                            'Sessions: Secure cookie behind Caddy, idle expiry, deactivated admins lose access within a minute',
                            'Login: per-user rate limit, MFA cancelled after 5 failures, log lines can no longer be forged',
                            'WordPress: fail2ban filter trusts Cf-Connecting-Ip only from Cloudflare; wp-harden ban rejects local/Cloudflare IPs; scan detects PHP inside images',
                            'Cluster/federation API: path traversal fixes, federated peer token no longer valid for cluster API, bad-token throttle, secrets masked in panel_log',
                            'Federation and hostings: command injection and rollback deletion fixed; domain/user/path validation',
                            'File manager and portal uploads no longer follow symlinks out of the hosting',
                            'URL migration only to public IPs, SSH hosts starting with a dash rejected, XSS in buttons (View::js), minimal CSP',
                            'Federation SSH key: federation-ssh-guard replaces the shell regex (rsync; cmd gave root); existing keys must be migrated by hand',
                            'Passwords out of the command line (migrations, DB dumps, replication, mail, webmail, carddav): env, stdin or 0600 files',
                            'Log viewer/truncate: only logs folders under /var/www/vhosts, never .env or wp-config',
                            'XSS: about 70 more onclick/onsubmit handlers moved to View::js() in 20 views',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.308',
                'date' => '2026-10-05',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => ['El servidor de reserva salia "no sano" en el relevo: tiene 80/443 cerrados a proposito (se abren al promover); ahora cuenta su panel', 'Monitor sin trafico web si /var/log/caddy era de root: se deja a nombre de caddy'],
                        'en' => ['Standby server no longer reported unhealthy because its web ports are closed on purpose', 'Hosting access log owned by caddy so the monitor gets web traffic'],
                    ],
                    'added' => [
                        'es' => ['Vigilancia de certificados cada 6 h: cada web de Caddy con certificado valido para su nombre y renovado (aviso si falta o caduca en menos de 14 dias; explica el efecto con proxy strict/full/gris)', 'MCP cert_status: certificados de todas las webs de un servidor'],
                        'en' => ['Certificate watch every 6 h for every Caddy site (valid for its name, renewed)', 'MCP cert_status'],
                    ],
                ],
            ],
            [
                'version' => '1.0.307',
                'date' => '2026-10-04',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => ['cf_zone_ssl / cf_zone_ssl_set siempre decian que faltaba el permiso (leian mal la respuesta de Cloudflare); con all=true consulta solo modo y automatico', 'Los avisos se pueden cambiar desde una copia: se envian al master, que los guarda y reparte', 'cf_zone_ssl_set comprueba el certificado del destino de cada registro con proxy y admite all=true (solo cambia las zonas seguras)', 'Zona de dominios de dos niveles (aca.org.es, limpa.co.uk) no se encontraba'],
                        'en' => ['cf_zone_ssl tools misread Cloudflare responses', 'Alert rules can be changed from a replica (forwarded to the master)'],
                    ],
                    'added' => [
                        'es' => ['Silenciar un aviso solo en un servidor (p. ej. Disco lleno de nitro), en Avisos y por MCP (nitro:DISK_HIGH)', 'dns_record_set avisa al encender el proxy naranja si la zona esta en Flexible o Automatico', 'cf_zone_ssl all=true consulta en paralelo (segundos en vez de minutos)'],
                        'en' => ['Mute an alert type on a single server'],
                    ],
                ],
            ],
            [
                'version' => '1.0.306',
                'date' => '2026-10-04',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['MCP cf_zone_ssl: modo SSL de las zonas de Cloudflare, si esta en Automatico y reglas que lo cambian', 'MCP cf_zone_ssl_set: poner una zona en Full (strict) y sacarla de Automatico, comprobando antes el certificado del origen', 'cloudflare_tokens dice si el token puede leer el modo SSL'],
                        'en' => ['MCP cf_zone_ssl and cf_zone_ssl_set: read and set Cloudflare zone SSL mode (Full strict), with origin certificate check'],
                    ],
                ],
            ],
            [
                'version' => '1.0.305',
                'date' => '2026-10-04',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['Cada correo de aviso explica que significa, que hacer y como silenciarlo; asuntos del monitor legibles', 'Se pueden silenciar reinicio del servidor y monitor sin medidas'],
                        'en' => ['Alert emails explain what they mean, what to do and how to mute them; readable monitor subjects'],
                    ],
                ],
            ],
            [
                'version' => '1.0.304',
                'date' => '2026-10-04',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => ['Monitor sin trafico web en nodos que recibieron las webs por sincronizacion o relevo: el registro de accesos de Caddy se asegura cada 30 min para todos los hostings (tambien ancho de banda por hosting y fail2ban de WordPress)', 'Copia de configuracion del master: avisa solo cuando cambia la lista (antes cada hora) y se pueden excluir elementos propios del master (MCP config_mirror exclude, cluster-switch mirror-exclude)'],
                        'en' => ['Monitor web traffic missing on nodes that got sites via sync/failover: hosting access log ensured every 30 min', 'Config mirror warnings only when the list changes; items can be excluded from the copy'],
                    ],
                    'added' => [
                        'es' => ['MCP monitor_stats: estadisticas de un servidor (media, pico, p95) por periodo y trafico por hosting, con node', 'Avisos: se pueden silenciar cola de correo pausada y replica con problemas', 'Ajustes > Avisos en una copia: explica que se cambia en el master y enlaza a su pagina'],
                        'en' => ['Alerts: mail queue and replication types can be muted', 'Settings > Alerts on a replica links to the master'],
                    ],
                ],
            ],
            [
                'version' => '1.0.303',
                'date' => '2026-10-04',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => ['Analisis de WordPress: puertas traseras que ejecutan lo que llega en una cookie, PHP disfrazado en languages, carpetas extrañas de wp-content con PHP, temas sin usar (las 6 que se escaparon en filmsinfest)', 'Temas modificados: muestra el diff (puede ser una personalizacion legitima que se perderia al reinstalar)'],
                        'en' => ['WordPress scan: cookie-driven backdoors, PHP disguised in languages, unknown wp-content dirs with PHP, unused themes', 'Modified themes show the diff'],
                    ],
                    'security' => [
                        'es' => ['Caddy: sin PHP en wp-content/languages (standard); en strict, los PHP de los temas no se abren por URL'],
                        'en' => ['Caddy: no PHP in wp-content/languages; in strict, theme PHP files are not directly reachable'],
                    ],
                ],
            ],
            [
                'version' => '1.0.302',
                'date' => '2026-10-04',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Mail Node Degraded: solo el master, reintento, aviso si dura 5 min seguidos y aviso de recuperacion (antes un correo por cada corte de 1 min)', 'Ya no culpa a PostgreSQL cuando lo que no respondio fue la API del nodo', 'Las actualizaciones ya no repiten avisos: el estado de las vigilancias pasa de storage/cache a storage/state', 'Hardening: solo avisa si falla un control nuevo', 'Analisis de WordPress: temas contra wordpress.org (y el activo), drop-ins y PHP sueltos de wp-content, ofuscacion SC_*_BEGIN y lineas de mas de 3000 caracteres fuera de ficheros originales'],
                        'en' => ['Mail node alert: master only, retry, 5-minute sustain, recovery notice', 'No longer blames PostgreSQL when the node API did not answer', 'Updates no longer repeat alerts (watch state moved to storage/state)', 'Hardening alerts only on newly failing controls'],
                    ],
                    'added' => [
                        'es' => ['Ajustes > Avisos: silenciar tipos, aceptar controles de hardening, umbral o silencio por disco y servidor, minutos del aviso de correo; se copia a los nodos', 'MCP alerts_status y alerts_configure', 'Docs: Avisos'],
                        'en' => ['Settings > Alerts: mute types, accept hardening controls, per-disk thresholds, mail alert delay; pushed to nodes', 'MCP alerts_status and alerts_configure', 'Docs: Alerts'],
                    ],
                ],
            ],
            [
                'version' => '1.0.301',
                'date' => '2026-10-04',
                'badge' => 'warning',
                'changes' => [
                    'added' => [
                        'es' => ['Blindar WordPress por hosting: standard (por defecto; xmlrpc cerrado salvo Jetpack, sin PHP en uploads, ficheros sensibles y ?author= en 403) y strict (codigo de solo lectura para PHP + sin instalar/editar plugins; desbloqueo temporal para actualizar)', 'Analisis de infeccion sin ejecutar el PHP del sitio: nucleo y plugins contra wordpress.org, puertas traseras, uploads, mu-plugins, administradores', 'Limpieza sin borrar: cuarentena, reinstalar nucleo/plugin/tema desde wordpress.org, claves nuevas de wp-config', 'MCP: wordpress_status, wordpress_scan, wordpress_harden, wordpress_repair; Docs: Blindar WordPress'],
                        'en' => ['Per-hosting WordPress hardening (standard/strict)', 'Infection scan without executing site PHP', 'Non-destructive cleanup (quarantine, reinstall from wordpress.org, rotate salts)', 'MCP WordPress tools and docs'],
                    ],
                    'security' => [
                        'es' => ['Los baneos de fail2ban de WordPress no servian detras del proxy de Cloudflare: ahora tambien se banea en Caddy por Cf-Connecting-Ip'],
                        'en' => ['WordPress fail2ban bans now also apply in Caddy by Cf-Connecting-Ip (iptables bans were useless behind Cloudflare)'],
                    ],
                    'fixed' => [
                        'es' => ['apply-master-caddyfile --apply fallaba con webs PHP (*.musedock.com): los objetos vacios de caddy adapt ("file": {}) se convertian en [] al pasar por PHP', 'Ficha de hosting suspendido: aviso por $hasMailForDelete sin definir'],
                        'en' => ['apply-master-caddyfile --apply failed for PHP sites: empty objects from caddy adapt became [] in PHP'],
                    ],
                ],
            ],
            [
                'version' => '1.0.300',
                'date' => '2026-10-04',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['Ajustes > MCP: interruptor "Permitir consultas reenviadas desde otros nodos" (activado por defecto); si se apaga, el nodo solo responde a su propio token', 'Aviso en Ajustes > MCP y guia en Docs (MCP entre nodos): desde el MCP de un panel se leen los demas nodos de su cluster sin su token, solo lectura', 'Las consultas reenviadas quedan en el registro de actividad del nodo consultado (herramienta y nodo origen)'],
                        'en' => ['Settings > MCP: "Allow forwarded queries from other nodes" toggle (on by default)', 'Notice and Docs guide on cross-node MCP access (read-only, no per-node token needed)', 'Forwarded queries are logged on the queried node'],
                    ],
                    'security' => [
                        'es' => ['page_check se niega a abrir rutas con pinta de accion (logout, delete, restart, apply...)'],
                        'en' => ['page_check refuses action-like paths'],
                    ],
                ],
            ],
            [
                'version' => '1.0.299',
                'date' => '2026-10-04',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => ['Las migraciones de tipo clase (up()) no se ejecutaban y se apuntaban como hechas: el ejecutor llama a up() y una migracion de reparacion crea solo las tablas que falten (Dominios 500 en Nitro)'],
                        'en' => ['Class-style migrations (up()) never ran but were recorded: runner now calls up() and a repair migration creates only missing tables'],
                    ],
                    'added' => [
                        'es' => ['MCP page_check: carga una pagina como administrador y devuelve el error real', 'MCP panel_errors: ultimos errores de los registros del panel con secretos tapados', 'page_check, panel_errors y witnesses_status aceptan node (otro nodo)'],
                        'en' => ['MCP page_check: loads a panel page as admin and returns the real error', 'MCP panel_errors: latest errors from panel logs with secrets masked'],
                    ],
                ],
            ],
            [
                'version' => '1.0.298',
                'date' => '2026-10-04',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['bin/page-check.php /ruta: carga una pagina como administrador desde la terminal y muestra el error real'],
                        'en' => ['bin/page-check.php /path: loads a page as admin from the terminal and shows the real error'],
                    ],
                ],
            ],
            [
                'version' => '1.0.297',
                'date' => '2026-10-04',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['El instalador ejecuta de verdad las migraciones (bin/migrate.php)', 'schema.sql: hosting_domain_aliases con customer_id y target_url + migracion de reparacion (pagina Dominios 500 en instalaciones nuevas)', 'Entrada alternativa: sin modulo de Cloudflare es un aviso, no un error (renueva por TLS-ALPN)'],
                        'en' => ['Installer really runs migrations (bin/migrate.php)', 'schema.sql: hosting_domain_aliases with customer_id/target_url + repair migration', 'Alternate ingress: missing Cloudflare module is a warning, not an error'],
                    ],
                ],
            ],
            [
                'version' => '1.0.296',
                'date' => '2026-10-04',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Un nodo que vuelve tras un relevo pide al nuevo master su configuracion de relevo, y el master la reenvia cada 30 min (antes podia quedarse creyendose el principal)', 'Explicacion correcta de los modos manual/semi-auto/auto en Cluster → Failover, con ejemplo'],
                        'en' => ['A node rejoining after a failover pulls the failover config from the new master; the master re-pushes it every 30 min', 'Correct explanation of manual/semi-auto/auto modes with an example'],
                    ],
                    'added' => [
                        'es' => ['Ajustes → Testigos: estado en vivo, generador del script de instalacion (agnostico, sin secretos, clave creada en el testigo) y registro con contrasena de administrador', 'Docs: Testigos externos', 'MCP witnesses_status: testigos, si responden y estado del vigilante de entrada (sin claves)', 'Docs: ejemplo hora a hora de cada modo de relevo', 'Aviso si un testigo no responde 10 min'],
                        'en' => ['Settings → Witnesses: live status, install script generator (agnostic, no secrets) and registration with admin password', 'Docs: external witnesses', 'Docs: hour-by-hour example of each failover mode', 'Alert when a witness is unreachable for 10 min'],
                    ],
                ],
            ],
            [
                'version' => '1.0.295',
                'date' => '2026-10-04',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['Agente testigo v3: resolve_host para entradas con IP dinamica (addr = IP actual); el vigilante de entrada lo reconoce'],
                        'en' => ['Witness agent v3: resolve_host for dynamic-IP ingresses (addr = current IP); recognised by the ingress watcher'],
                    ],
                ],
            ],
            [
                'version' => '1.0.294',
                'date' => '2026-10-04',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['Testigos externos en el panel (bin/witness.php) con huella del certificado fijada y clave sin pasar por argumentos', 'El relevo automatico pregunta a los testigos y no toma el mando si el principal responde por su entrada alternativa', 'Vigilante de entrada (bin/ingress-watch.php): ONO caida o muy lenta y Orange bien → mueve el DNS a Orange y lo devuelve al estabilizarse'],
                        'en' => ['External witnesses in the panel (bin/witness.php) with pinned certificate fingerprint', 'Automatic failover asks witnesses and does not take over if the primary answers via its alternate ingress', 'Ingress watcher (bin/ingress-watch.php): primary line down or very slow and alternate ok → DNS moved to alternate and back when stable'],
                    ],
                    'changed' => [
                        'es' => ['Agente testigo v2: saludo TLS por conexion con tiempo limite, IP privada exacta, addr/name en el estado'],
                        'en' => ['Witness agent v2: per-connection TLS handshake with timeout, exact private IP check, addr/name in status'],
                    ],
                ],
            ],
            [
                'version' => '1.0.293',
                'date' => '2026-10-04',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'es' => ['Agente testigo por HTTPS (tls_cert/tls_key, huella fijada por el panel); en IP publica sin TLS no arranca'],
                        'en' => ['Witness agent over HTTPS (tls_cert/tls_key, fingerprint pinned by the panel); refuses public IP without TLS'],
                    ],
                ],
            ],
            [
                'version' => '1.0.292',
                'date' => '2026-10-04',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Al promover, las webs del Caddyfile del master se ponen de verdad: validacion con el entorno de Caddy (runuser lo borraba), inyeccion por la API con --resume (solo lo que falta, solo 443), aviso si falla y cluster-switch.php apply-master-caddyfile'],
                        'en' => ['On promotion, the master Caddyfile sites are really applied: validation with Caddy env, API injection with --resume, alert on failure, apply-master-caddyfile'],
                    ],
                    'added' => [
                        'es' => ['bin/witness-agent.py: agente testigo solo ojos (comprobaciones fijas https/tcp, latencia y perdidas, con clave)'],
                        'en' => ['bin/witness-agent.py: eyes-only witness agent (fixed https/tcp checks, latency and loss, keyed)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.291',
                'date' => '2026-10-04',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['El cluster-worker repone cada 5 min las rutas de redirecciones sueltas y de CardDAV que falten en Caddy (se perdian en cambios de rol)', 'Entrada alternativa: la comprobacion responde ok-<nombre> del nombre de comprobacion, no del hostname', 'Entrada alternativa: /api/ingress/domains no pasa por ALLOWED_IPS (tiene clave propia); certificado del nombre de comprobacion por reto DNS'],
                        'en' => ['The cluster-worker restores missing standalone-redirect and CardDAV routes every 5 min', 'Alternate ingress: health check answers ok-<name> from the health name'],
                    ],
                ],
            ],
            [
                'version' => '1.0.290',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['Entrada alternativa por proxy de SNI con PROXY protocol v2 (bin/ingress.php): puerto aparte solo desde la IP del proxy, nombre de comprobacion, cortafuegos y mapa de dominios con clave (/api/ingress/domains)'],
                        'en' => ['Alternate ingress via an SNI proxy with PROXY protocol v2 (bin/ingress.php): separate port only from the proxy IP, health name, firewall and keyed domain map (/api/ingress/domains)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.289',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'Republicación de 1.0.288 sin cambios.',
                    ],
                ],
            ],
            [
                'version' => '1.0.288',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Al abrir una terminal (SSH o VS Code) en una copia, un aviso de que lo que se edite ahí lo sobrescribe el master.',
                        'En modo auto, tras un relevo por caída, el mando vuelve al titular cuando lleva un rato respondiendo bien y está al día.',
                    ],
                    'fixed' => [
                        'Al promover por caída del master se acepta la réplica si aplicó todo lo recibido y recibía hasta hace poco.',
                    ],
                ],
            ],
            [
                'version' => '1.0.287',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'Republicación de 1.0.286 sin cambios.',
                    ],
                ],
            ],
            [
                'version' => '1.0.286',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'La ficha de un hosting con correo salía con la cabecera rota (comillas en el texto de la ventana).',
                    ],
                ],
            ],
            [
                'version' => '1.0.285',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Tras un cambio de rol o un dns-failover manual el relevo DNS queda Normal con los papeles correctos; cluster-switch.php failover-normalize', 'GTID de MariaDB comparado con gtid_current_pos del nuevo master (evita copias completas tras un sembrado)', 'Ficha del hosting: cabecera rota en hostings con correo (comillas en el boton Suspend)', 'Aviso en la terminal (VS Code y SSH) cuando el servidor es copia o esta apartado; solo avisa, desaparece al mandar', 'Vuelta automatica al titular en modo auto: tras un relevo por caida, cuando el titular lleva 15 min estable y es copia al dia, se le devuelve el mando con el cambio de rol planificado (semiauto: aviso)', 'Relevo automatico por caida: PG se promueve si la replica recibia hace < 15 min y aplico todo (antes se bloqueaba siempre)', 'Relevo automatico revisado: ahora si promueve (IPs VPN vs publicas), promueve antes de mover el DNS, el master nunca mueve el DNS, testigos caidos no bloquean, vuelta antigua (resync + rsync --delete) eliminada'],
                        'en' => ['After a role switch or manual dns-failover the DNS failover is left Normal with the right roles; cluster-switch.php failover-normalize'],
                    ],
                ],
            ],
            [
                'version' => '1.0.284',
                'date' => '2026-10-03',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => ['Promocion PG: con la replica conectada se mide lo pendiente (<= 16 MB), no segundos desde la ultima transaccion (bloqueaba con el master en solo lectura)', 'Antes de promover se espera a que la replica tenga todo el WAL del master (hasta 2 min); si no, se vuelve atras', 'Promocion a medias sin DNS movido: se vuelve atras solo (el otro apartado, este sirve las webs)', 'Avisos de cambio parado tambien a traves del otro nodo (notify-relay)', 'El antiguo master ya no se siembra MariaDB por el aviso reconfigure-replication; PG nunca por aviso; MariaDB solo por GTID', 'Panel de rescate con los mismos certificados que Caddy', 'Monitorizacion: agregacion horaria fallaba en instalaciones nuevas (columnas avg_val...): migracion + schema.sql corregido', 'El demote no recopia MariaDB si ya replica del nuevo master', 'Al promover se reserva el WAL del antiguo master (slot) para que la vuelta sea rebobinado; el rebobinado comprueba 90 s que replica de verdad', 'pg_basebackup con limite de velocidad (20 MB/s por defecto) y avance cada 15 s; nuevo cluster-switch.php pg-rebuild', 'El rebobinado ya no copia antes la carpeta de datos entera (pre-rewind)'],
                        'en' => ['PG promotion: with a connected replica pending WAL is measured (<= 16 MB), not seconds since last transaction', 'Wait for the replica to have all master WAL before promoting (up to 2 min), else roll back', 'Half promotion without DNS moved: automatic rollback', 'Stopped-switch alerts also relayed through the other node', 'Old master no longer re-seeds MariaDB on reconfigure-replication; PG never via broadcast; MariaDB GTID only', 'Rescue panel reuses Caddy certificates', 'Monitoring: hourly rollup failed on fresh installs (avg_val columns): migration + fixed schema.sql', 'Demote no longer re-copies MariaDB if already replicating from the new master', 'Promotion reserves the old master WAL (slot) so the return is a rewind; rewind verifies streaming for 90 s', 'pg_basebackup rate-limited (20 MB/s default) with progress; new cluster-switch.php pg-rebuild'],
                    ],
                    'added' => [
                        'es' => ['Progreso del cambio de rol en el Dashboard de los dos nodos, persistente al recargar'],
                        'en' => ['Role switch progress on both nodes dashboards, persistent across reloads'],
                    ],
                ],
            ],
            [
                'version' => '1.0.283',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Caddy ya no anade "www." a los subdominios (solo a la raiz de la zona, o si el www existe en el DNS); bin/caddy-drop-www-subdomains.php limpia las rutas que ya existian'],
                        'en' => ['Caddy no longer adds "www." to subdomains (only to the zone apex, or if the www exists in DNS); bin/caddy-drop-www-subdomains.php cleans existing routes'],
                    ],
                ],
            ],
            [
                'version' => '1.0.282',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['El nodo apartado (cambio de rol o master caducado) ya no acepta correo ni sirve buzones: antes los dos nodos recibian a la vez y la replica renumeraba mensajes. Vuelve solo al reactivarse o al quedar como copia'],
                        'en' => ['A fenced node (role switch or stale master) no longer accepts mail or serves mailboxes: both nodes used to receive at once and replication renumbered messages. It resumes when unfenced or once it is a replica'],
                    ],
                    'added' => [
                        'es' => ['El cambio de rol muestra el plan DNS antes de la contraseña (cambian, por CNAME, nombres de maquina, no se pueden mover) y avisa si el nombre del panel se va al nuevo master (recarga por IP)', 'Correo del cambio de rol con informe DNS: cambiados, fallidos y dominios que no se pudieron mover', 'Docs: Failover - que se mueve en el DNS y por que (CNAME, nombres de maquina, solo Cloudflare)', 'Plan DNS mas rapido: una lectura por zona (el MCP ya no se pasa del tiempo)', 'MCP: domain_redirects (lectura) y domain_redirect_create (plan previo, comprueba conflictos con hostings/alias/Caddy y si el DNS llega aqui; sin borrado)', 'Lista de nodos del Dashboard plegable (tipo, puede tomar el mando, 6/6) con detalle al desplegar', 'Al terminar el cambio de rol: botones Recargar este panel y Abrir el panel del otro nodo (por IP)', 'Docs: guia de Failover con la configuracion paso a paso'],
                        'en' => ['Role switch shows the DNS plan before the password and warns if the panel name moves to the new master (reloads by IP)', 'Role switch email with DNS report: changed, failed and domains that could not be moved', 'Docs: Failover - what moves in DNS and why', 'Faster DNS plan: one read per zone', 'MCP: domain_redirects (read) and domain_redirect_create (plan first, conflict and DNS checks; no delete)', 'Collapsible node list on the dashboard (type, can take over, 6/6) with details on expand', 'After a role switch: Reload this panel and Open the other node panel (by IP) buttons', 'Docs: step-by-step failover setup guide'],
                    ],
                ],
            ],
            [
                'version' => '1.0.281',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['El Dashboard del master muestra que copia guarda cada nodo (ficheros, cada PostgreSQL, MariaDB, Redis, correo) y su tipo: replica completa, a medias o solo ficheros', 'Docs: guia "Cambio de rol y slave completo" (tipos de nodo, preparar un slave completo paso a paso, cluster-switch.php)'],
                        'en' => ['Master dashboard shows what each node holds (files, each PostgreSQL, MariaDB, Redis, mail) and its type: full replica, partial or files only', 'Docs: "Role switch and full slave" guide'],
                    ],
                    'fixed' => [
                        'es' => ['La red de la VPN ya no esta escrita a fuego (10.10.70.x): se lee de la interfaz WireGuard', 'Replicacion lista las instancias PostgreSQL reales del servidor (no "16/musemind" fijo); g1g2-apply.php exige --slave', 'Cambio de rol: "copia al dia" de PostgreSQL se mide por WAL pendiente (menos de 16 MB) y no por segundos desde la ultima transaccion, que bloqueaba bases sin escrituras recientes'],
                        'en' => ['VPN network no longer hardcoded (10.10.70.x): read from the WireGuard interface', 'Role switch: PostgreSQL "up to date" now measured by pending WAL (under 16 MB) instead of seconds since the last transaction, which blocked idle databases'],
                    ],
                ],
            ],
            [
                'version' => '1.0.280',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['Boton "Pasar el mando a…" / "Tomar el mando" en el Dashboard: cambio de rol planificado completo (comprobaciones, apartar, promover comprobando escrituras, DNS, invertir relevo, antiguo master como copia en vivo) con avance paso a paso y correo final. Tambien cluster-switch.php switch-check / switch-to'],
                        'en' => ['"Hand over to…" / "Take over" button on the dashboard: full planned role switch (checks, fence, promote with write check, DNS, swap failover roles, old master as live replica) with step-by-step progress and final email. Also cluster-switch.php switch-check / switch-to'],
                    ],
                    'fixed' => [
                        'es' => ['El Dashboard ya no avisa de desincronizacion por envios de la config de relevo superados por uno posterior correcto (se marcan como cancelados)', 'Los avisos salen con el remitente del servidor que envia (antes el del master en todos)', 'El boton "Pasar el mando a…" no abria la ventana (se ejecutaba antes de cargar SweetAlert)', 'Al promover se abren tambien los puertos del correo (25, 465, 587, 993, 143) si el nodo tiene correo', 'Al promover ya no se etiquetan reglas de firewall que ya existian (al volver a slave se borraban y cerraban 80/443)'],
                        'en' => ['The dashboard no longer warns about drift for failover-config pushes superseded by a later successful one (marked cancelled)', 'The "Hand over to…" button did not open its dialog (ran before SweetAlert loaded)', 'Promote also opens the mail ports (25, 465, 587, 993, 143) when the node has mail', 'Promote no longer tags pre-existing firewall rules (demote used to delete them, closing 80/443)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.279',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'La configuración del relevo se envía entera y supera los envíos fallidos anteriores: el Dashboard ya no avisa de una desincronización ya resuelta.',
                    ],
                ],
            ],
            [
                'version' => '1.0.278',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['El sembrado de MariaDB fallaba si habia una replica anterior (arrancaba sola al reiniciar): ahora STOP + RESET SLAVE ALL antes de importar (no toca datos)'],
                        'en' => ['MariaDB seeding failed when an older replica existed (it auto-started on restart): now STOP + RESET SLAVE ALL before importing (no data touched)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.277',
                'date' => '2026-10-03',
                'badge' => 'danger',
                'changes' => [
                    'fixed' => [
                        'es' => ['Grave: al promover, una base PostgreSQL podia quedarse como replica en solo lectura si la consulta de estado fallaba. Ahora standby.signal manda, se comprueba que acepta escrituras y si no, es error', 'El panel de rescate tiene certificado tambien para el nombre del panel y del servidor', 'La copia completa de PostgreSQL tambien crea su slot y deja una sola conexion con el .pgpass permanente (normalizeStandbyConf)', 'Se registra el motivo real cuando falla pg_rewind', 'MariaDB GTID: se comprueba log_slave_updates en el nuevo master y las replicas lo activan', 'Error de permisos de MariaDB con el GRANT exacto', 'demote devuelve el Caddyfile propio, quita el aislamiento y arranca Caddy'],
                        'en' => ['Critical: on promote a PostgreSQL cluster could stay a read-only replica if the status query failed. standby.signal now decides, writes are verified, otherwise it is an error', 'The rescue panel certificate also covers the panel and server names', 'Full PostgreSQL copy also creates its slot and leaves a single connection with the permanent .pgpass (normalizeStandbyConf)', 'The real pg_rewind failure reason is logged', 'MariaDB GTID: log_slave_updates checked on the new master and enabled on replicas', 'MariaDB permission error shows the exact GRANT', 'demote restores the own Caddyfile, clears fencing and starts Caddy'],
                    ],
                ],
            ],
            [
                'version' => '1.0.276',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['El panel de rescate usa la misma autoridad de certificados que el Caddy principal (los otros nodos no podian usar su API)', 'adopt-peer comprueba que SSH entra de verdad antes de activar la copia de ficheros'],
                        'en' => ['The rescue panel uses the same certificate authority as the main Caddy (other nodes could not use its API)', 'adopt-peer checks that SSH really works before enabling file sync'],
                    ],
                ],
            ],
            [
                'version' => '1.0.275',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['Panel de rescate (bin/panel-rescue.php): con el servidor apartado (fence) el panel sigue accesible en https://IP:8444 con un Caddy minimo que solo lleva al panel; fence lo arranca y unfence lo para', 'Aviso rojo en todo el panel con el servidor apartado', 'El aislamiento sobrevive a un reinicio (Caddy principal no arranca, si el panel de rescate) y el master caducado que vuelve tras una caida tambien para Caddy y lsyncd', 'demote de MariaDB sin copia completa cuando no hay escrituras divergentes (GTID current_pos); si no, copia completa', 'El antiguo master que vuelve se convierte solo en espejo si PostgreSQL (WAL vs bifurcacion del timeline) y MariaDB (GTID) no tienen escrituras propias; si no, se queda apartado y avisa (cluster_auto_rejoin)', 'cluster-switch.php muestra el avance en directo', 'demote ahora convierte Redis en replica, y promote siempre reactiva Caddy si el nodo estuvo apartado'],
                        'en' => ['Rescue panel (bin/panel-rescue.php): with the server fenced the panel stays reachable at https://IP:8444 through a minimal Caddy that only proxies the panel; fence starts it and unfence stops it', 'Red banner across the panel while the server is fenced', 'Fencing survives a reboot (main Caddy does not start, rescue panel does) and a stale master returning after an outage also stops Caddy and lsyncd', 'MariaDB demote without a full copy when there are no divergent writes (GTID current_pos); otherwise full copy', 'A returning old master becomes a mirror automatically when PostgreSQL (WAL vs timeline fork) and MariaDB (GTID) have no own writes; otherwise stays fenced and alerts (cluster_auto_rejoin)', 'cluster-switch.php shows live progress', 'demote now turns Redis into a replica, and promote always re-enables Caddy if the node was fenced'],
                    ],
                ],
            ],
            [
                'version' => '1.0.274',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['failover_dns_plan leia los CNAME de todas las zonas dos veces y por MCP se pasaba del tiempo limite'],
                        'en' => ['failover_dns_plan read every zone CNAME twice and timed out over MCP'],
                    ],
                ],
            ],
            [
                'version' => '1.0.273',
                'date' => '2026-10-03',
                'badge' => 'danger',
                'changes' => [
                    'fixed' => [
                        'es' => ['Grave: el relevo dejaba fuera las webs que apuntan al servidor por CNAME (la regla de nombres de maquina frenaba tambien el nombre al que apuntan). Ahora un nombre de maquina solo se queda quieto si ningun dominio apunta a el por CNAME'],
                        'en' => ['Critical: failover left out sites pointing to the server via CNAME (the machine-name rule also froze their target). A machine name now stays put only if no domain CNAMEs to it'],
                    ],
                ],
            ],
            [
                'version' => '1.0.272',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Herramientas MCP como cluster_drift aceptan parte del nombre del nodo ("Filemon"), como las demas', 'Al apartar un nodo (fence) se para lsyncd (borraba en el nuevo master lo subido durante el relevo) y la BD del propio panel sigue con escritura', 'Tras promover, el aviso a los nodos usa la IP por la que se llega a cada uno (VPN), no la publica'],
                        'en' => ['MCP tools such as cluster_drift accept part of the node name ("Filemon"), like the others', 'Fencing a node stops lsyncd (it deleted on the new master what was uploaded during the failover) and keeps the panel DB writable', 'After promotion, nodes are told the IP that reaches them (VPN), not the public one'],
                    ],
                    'added' => [
                        'es' => ['bin/cluster-switch.php: cada paso de un cambio de roles desde la terminal (status, push-config, dns-plan, fence, unfence, promote, demote, dns-failover, dns-failback)'],
                        'en' => ['bin/cluster-switch.php: each switchover step from the terminal (status, push-config, dns-plan, fence, unfence, promote, demote, dns-failover, dns-failback)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.271',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Webmail del slave daba 500: webmail-node-config.php crea las carpetas de datos de Roundcube (fuera de /opt, lsyncd no las copia) y, si Redis es replica de solo lectura, guarda las sesiones en ficheros'],
                        'en' => ['Slave webmail returned 500: webmail-node-config.php creates the Roundcube data dirs (outside /opt, not synced by lsyncd) and, when Redis is a read-only replica, stores sessions in files'],
                    ],
                ],
            ],
            [
                'version' => '1.0.270',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['webmail-move-db.php fallaba al restaurar (postgres no podia leer la copia de root); ahora la lee por la entrada estandar. Repetirlo es seguro'],
                        'en' => ['webmail-move-db.php failed to restore (postgres could not read the root-owned dump); it now reads it from stdin. Safe to re-run'],
                    ],
                ],
            ],
            [
                'version' => '1.0.269',
                'date' => '2026-10-03',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['Webmail en espejo en el nodo de relevo: bin/webmail-move-db.php mueve la base de Roundcube al PostgreSQL que se replica (sin borrar la antigua); bin/webmail-node-config.php separa lo propio de cada nodo (BD del panel, Redis) en /etc/musedock/webmail-local.inc.php y, en el slave, activa el webmail y su ruta de Caddy; el instalador ya lo hace'],
                        'en' => ['Mirrored webmail on the failover node: bin/webmail-move-db.php moves the Roundcube database to the replicated PostgreSQL (old one kept); bin/webmail-node-config.php keeps node-specific settings (panel DB, Redis) in /etc/musedock/webmail-local.inc.php and, on the slave, enables webmail and its Caddy route; the installer does it too'],
                    ],
                    'fixed' => [
                        'es' => ['mail-repair-local.php ahora dice cuando cambia las tablas de OpenDKIM (antes decia "ya estaba bien")'],
                        'en' => ['mail-repair-local.php now reports OpenDKIM table changes (it used to say "already fine")'],
                    ],
                ],
            ],
            [
                'version' => '1.0.268',
                'date' => '2026-10-02',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Mensajes del panel como toasts flotantes en todo el panel (tambien login, MFA y setup): ya no mueven la pagina; exito/info se van solos a los 6 s, error/aviso se quedan con boton Copiar'],
                        'en' => ['Panel messages are floating toasts everywhere (also login, MFA and setup): the page no longer shifts; success/info auto-close after 6 s, error/warning stay with a Copy button'],
                    ],
                    'added' => [
                        'es' => ['Credenciales pendientes para todo lo que crea el MCP (tipo, para que, datos de conexion; nunca en el chat). Nuevas: `database_create` (MySQL/PostgreSQL para un hosting) y `password_change_request` (solo solicita; un admin confirma con su contrasena en Ajustes → MCP; nunca root, sistema ni BD del panel). El MCP no tiene herramientas de borrado',
                            'MCP `mail_quota_request`: cambios de cuota (buzones o dominio entero) que el admin aprueba o rechaza en bloque en Ajustes → MCP → Cambios por aprobar (modal, sin contrasena)',
                            'Arreglado: el cambio de cuota de un buzon no llegaba a las replicas de correo',
                            'Correo recibido: Authentication-Results con spf/dkim/dmarc firmada con el myhostname (rspamd), quitando las que traiga el mensaje; OpenDKIM en modo s. Instalador + bin/mail-auth-results.php para servidores ya instalados',
                            'Caddy y tokens nuevos de Cloudflare (cfut_): caddy-dns/cloudflare < v0.2.4 los rechaza. caddy-build-run.php --force recompila con la ultima version, la validacion usa el entorno del servicio y el panel avisa en vez de poner un token que el modulo no acepta',
                            'Arreglado: webmail daba 500 (NOAUTH) desde que Redis exige contrasena; el instalador la incluye y bin/webmail-redis-auth.php la anade a un webmail instalado',
                            'Arreglado: `dns_record_set` rechazaba nombres con guion bajo (selector._domainkey, _dmarc, _acme-challenge)',
                            'Arreglado: el cambio de contrasena de un buzon no llegaba a las replicas de correo (tras un relevo valia la antigua)',
                            'Arreglado: crear base PostgreSQL desde /databases (usaba comillas de shell en vez de identificadores)',
                            'Los toasts solo muestran avisos (no datos internos como credenciales de una base recien creada)',
                            'El relevo ya no mueve los nombres de maquina: se deducen de los hostnames y nodos del cluster (sin nombres fijos), el master los envia al slave; extra en failover_dns_exclude; failover_dns_plan los lista',
                            'Textos del MCP sin nombres de una instalacion concreta (ejemplos con ejemplo.com)',
                            'MCP `fail2ban_manage`: IPs bloqueadas por jail, desbloquear y lista blanca (nunca quita)',
                            '`mail_dns_publish` con `spf_add` añade terminos al SPF existente (mismo registro); `dns_record_set` ya no crea un segundo SPF/DMARC (invalidaria ambos)',
                            '`mail_dns_publish` quita del SPF el include:_spf.mx.cloudflare.net sobrante cuando el MX ya no va a Cloudflare (edita, no borra)',
                            'MCP `mail_replication_status`: replica dsync de los buzones con el otro nodo, buzon a buzon (ultima sincronizacion, fallos, pendientes), y compara dominios/buzones/alias del master con cada replica',
                            'MCP `mail_resync_node` (master, plan/apply): reenvia todo el correo a un nodo replica sin borrar nada, opcionalmente con copia dsync completa',
                            '`mail_domain_verify` acepta un SPF que autoriza a este servidor junto a otros remitentes (mismo criterio que mail_dns_publish)',
                            'Selector DKIM por dominio (MCP `mail_dkim_selector`, `bin/mail-dkim-selector.php`): convive con la clave de otro remitente en default._domainkey; las tablas de OpenDKIM ahora sustituyen la linea del dominio',
                            '`bin/mail-repair-local.php dominio...` (root): rehace los ficheros de dominios de correo desde la BD (DKIM, OpenDKIM, Maildir, cuota) sin tocar BD ni DNS',
                            'El MCP por stdio no aplica acciones que modifican si no es root (antes quedaban a medias: BD si, ficheros no)',
                            'MCP `cloudflare_email_routing` lee las reglas y el MX aunque el token no pueda leer el estado de Email Routing (antes se saltaba la zona)'],
                        'en' => ['Pending credentials for everything the MCP creates (kind, purpose, connection details; never in chat). New: `database_create` (MySQL/PostgreSQL for a hosting) and `password_change_request` (request only; an admin confirms with their password in Settings → MCP; never root, system or panel DB). The MCP has no delete tools',
                            'MCP `mail_quota_request`: quota changes (mailboxes or whole domain) that the admin approves or rejects in bulk in Settings → MCP → Changes to approve (modal, no password)',
                            'Fixed: mailbox quota changes did not reach mail replicas',
                            'Received mail: Authentication-Results with spf/dkim/dmarc signed with myhostname (rspamd), stripping incoming ones; OpenDKIM in mode s. Installer + bin/mail-auth-results.php for existing servers',
                            'Caddy and new Cloudflare tokens (cfut_): caddy-dns/cloudflare < v0.2.4 rejects them. caddy-build-run.php --force rebuilds with the latest version, validation uses the service environment and the panel warns instead of setting a token the module rejects',
                            'Fixed: webmail returned 500 (NOAUTH) since Redis requires a password; the installer includes it and bin/webmail-redis-auth.php adds it to an installed webmail',
                            'Fixed: `dns_record_set` rejected names with underscores (selector._domainkey, _dmarc, _acme-challenge)',
                            'Fixed: mailbox password changes did not reach mail replicas (after a failover the old one still worked)',
                            'Fixed: creating a PostgreSQL database from /databases (used shell quotes instead of identifiers)',
                            'Toasts only show messages (not internal data such as fresh database credentials)',
                            'Failover no longer moves machine names: derived from cluster hostnames and nodes (nothing hardcoded), sent from master to slave; extras in failover_dns_exclude; failover_dns_plan lists them',
                            'MCP texts free of installation-specific names (examples use ejemplo.com)',
                            'MCP `fail2ban_manage`: banned IPs per jail, unban and whitelist (never removes)',
                            '`mail_dns_publish` with `spf_add` adds terms to the existing SPF (same record); `dns_record_set` no longer creates a second SPF/DMARC (both would be invalid)',
                            '`mail_dns_publish` removes the leftover include:_spf.mx.cloudflare.net from SPF once MX no longer points to Cloudflare (edits, never deletes)',
                            'MCP `mail_replication_status`: dsync mailbox replication with the partner node, per mailbox (last sync, failures, pending), and compares master domains/mailboxes/aliases with each replica',
                            'MCP `mail_resync_node` (master, plan/apply): pushes all mail to a replica node without deleting anything, optionally with a full dsync copy',
                            '`mail_domain_verify` accepts an SPF that authorizes this server alongside other senders (same rule as mail_dns_publish)',
                            'Per-domain DKIM selector (MCP `mail_dkim_selector`, `bin/mail-dkim-selector.php`): coexists with another sender key at default._domainkey; OpenDKIM tables now replace the domain line',
                            '`bin/mail-repair-local.php domain...` (root): rebuilds mail domain files from the DB (DKIM, OpenDKIM, Maildir, quota) without touching DB or DNS',
                            'The stdio MCP refuses to apply write actions when not root (they used to end half-done: DB yes, files no)',
                            'MCP `cloudflare_email_routing` reads rules and MX even when the token cannot read the Email Routing status (the zone used to be skipped)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.267',
                'date' => '2026-10-02',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Al guardar el token de Cloudflare en un nodo, Caddy se reinicia 3 s después de responder: reiniciarlo en el acto cortaba la petición y la cola lo reintentaba una y otra vez.',
                    ],
                ],
            ],
            [
                'version' => '1.0.266',
                'date' => '2026-10-02',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'Los avisos de éxito se cierran solos a los 4 s; los errores se muestran además en una ventana con el texto seleccionable y botón Copiar.',
                    ],
                ],
            ],
            [
                'version' => '1.0.265',
                'date' => '2026-10-02',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['**Token de Caddy sincronizado desde el master**: al guardar las cuentas Cloudflare, cada nodo (master y slaves) compara su CLOUDFLARE_API_TOKEN con el de la cuenta que contiene la zona del panel (antes: siempre la primera cuenta) y solo si cambia lo escribe y reinicia Caddy, tras comprobar con Cloudflare que esta activo. La casilla pasa a "Forzar token en Caddy". Resultado por nodo: actualizado, ya lo tenia, error, en cola o panel antiguo',
                            'El slave reiniciaba Caddy en mitad de la peticion del master ("unexpected eof" y reintentos en bucle desde la cola) y los nodos antiguos no tenian update-caddy-token.sh: ahora el panel (root) escribe /etc/default/caddy el mismo y programa el reinicio de Caddy 3 s despues de responder',
                            'Tras guardar con reinicio de Caddy se vuelve a la pestaña Failover (antes iba a Estado)',
                            'Los errores y avisos ya no se cierran solos a los 4 s: salen ademas en un modal con texto seleccionable y boton Copiar (en todo el panel)'],
                        'en' => ['**Caddy token synced from the master**: when saving Cloudflare accounts each node (master and slaves) compares its CLOUDFLARE_API_TOKEN with the token of the account holding the panel zone (previously: always the first account) and only if it differs writes it and restarts Caddy, after checking with Cloudflare that it is active. The checkbox becomes "Force token in Caddy". Per-node result: updated, already set, error, queued or outdated panel',
                            'The slave restarted Caddy in the middle of the master request ("unexpected eof" and looping queue retries) and older nodes lacked update-caddy-token.sh: the panel (root) now writes /etc/default/caddy itself and schedules the Caddy restart 3 s after replying',
                            'After saving with a Caddy restart the page returns to the Failover tab (it used to go to Status)',
                            'Errors and warnings no longer auto-close after 4 s: they also show in a modal with selectable text and a Copy button (panel-wide)'],
                    ],
                    'added' => [
                        'es' => ['MCP `cloudflare_caddy_token_sync` (master, plan/apply) y `cloudflare_tokens` indica si Caddy tiene el token correcto'],
                        'en' => ['MCP `cloudflare_caddy_token_sync` (master, plan/apply) and `cloudflare_tokens` reports whether Caddy has the right token'],
                    ],
                ],
            ],
            [
                'version' => '1.0.264',
                'date' => '2026-10-02',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Las cuentas de Cloudflare llegan a las copias con el token descifrado (cada panel cifra con su clave): el slave guardaba el texto cifrado y el token no servía («Invalid request headers»).',
                    ],
                ],
            ],
            [
                'version' => '1.0.263',
                'date' => '2026-10-02',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['**Los nodos slave guardaban los tokens de Cloudflare estropeados**: sin marcar "Actualizar token de Caddy" (o al pedir la configuracion) el master enviaba el token cifrado con su clave y el slave lo guardaba tal cual (Cloudflare: "Invalid request headers"). Ahora siempre viaja descifrado por el canal del cluster, el slave lo cifra con su clave y, si llega algo que no es un token, conserva el que tenia',
                            'Cuentas Cloudflare: el navegador podia rellenar el campo del token (vacio, tipo contraseña) con una contraseña guardada y se guardaba como token. Ahora el campo no se autocompleta y un token nuevo que Cloudflare no acepta no sustituye al anterior (se avisa)'],
                        'en' => ['**Slave nodes stored broken Cloudflare tokens**: without ticking "Update Caddy token" (or when pulling config) the master sent the token encrypted with its own key and the slave stored it as-is (Cloudflare: "Invalid request headers"). It now always travels decrypted over the cluster channel, the slave encrypts it with its own key and, if what arrives is not a token, keeps the previous one',
                            'Cloudflare accounts: the browser could autofill the (empty, password-type) token field with a saved password, which was stored as the token. The field no longer autofills and a new token Cloudflare rejects does not replace the previous one (warning shown)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.262',
                'date' => '2026-10-02',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['Al crear un dominio de correo (formulario y MCP) se detecta si ya es una web del panel (principal, dominio extra, alias o redireccion): se avisa con enlace al hosting y, sin cliente elegido, hereda el cliente del hosting',
                            'Mail → Dominios: etiqueta "Hosting" con enlace cuando el dominio tambien es una web; /domains: etiqueta "Correo" en los dominios con correo',
                            'MCP `caddy_domains`: todos los dominios que sirve Caddy y de donde vienen (hostings del panel, propios del panel, Caddyfile o anadidos por otra aplicacion como el CMS); avisa de rutas con @id repetido',
                            '`failover_dns_plan` revisa todo lo que sirve Caddy (tambien tenants del CMS) y separa lo que se quedaria atras de lo que no tiene DNS',
                            'MCP `domains_status`: estado de todos los dominios (registro por RDAP: activo/caducado/en redencion/libre, caducidad y registrador; DNS; donde se usa) con avisos de dominios perdidos que siguen en uso y de los que caducan en menos de 30 dias',
                            'Suspender un hosting puede quitarlo tambien de Caddy (dominio caducado o sin uso: sin pagina de mantenimiento ni certificados); no se borra nada y al reactivar se restaura',
                            'MCP `server_profile` (rol, relevo, nodos, cuentas Cloudflare, destino por defecto de los dominios nuevos, permisos) y las instrucciones del MCP piden leerlo al conectar; `server_profile_set` cambia el destino por defecto',
                            'MCP `cloudflare_tokens`: que tokens de Cloudflare usa el servidor (panel y Caddy), estado, id corto, zonas y permisos de lectura, sin mostrarlos',
                            'MCP `mail_domain_alias`: un dominio de correo sinonimo de otro (X@alias se entrega en X@destino) con catch-all @alias → @destino; se niega si el alias tiene buzones propios; no toca el DNS',
                            'MCP `cloudflare_email_routing`: que dominios reciben correo por Email Routing de Cloudflare, con sus reglas, catch-all, MX y si ya estan en el correo del panel (avisa si el token no puede leer las reglas)',
                            'MCP `firewall_check_ip`: que puede hacer una IP concreta contra el servidor (servicios a los que llega o no y por que regla, si es de confianza, si fail2ban la bloquea), en tiempo real',
                            'MCP `monitor_status` (estado, ultimos valores, avisos 24 h con detalle, problemas abiertos, errores del recolector) y `monitor_configure` (activar y umbrales)',
                            'MCP `dns_records` (leer la zona) y `dns_record_set` (crear o modificar A/AAAA/CNAME/TXT/MX; nunca borra): plan primero y, para aplicar, nuevo interruptor "Permitir editar DNS en Cloudflare" en Ajustes → MCP (apagado por defecto)'],
                        'en' => ['Creating a mail domain (form and MCP) detects whether it is already a panel website (main, extra domain, alias or redirect): it warns with a link to the hosting and, with no customer chosen, inherits the hosting customer',
                            'Mail → Domains: "Hosting" badge linking to the account when the domain is also a website; /domains: "Mail" badge on domains with mail',
                            'MCP `caddy_domains`: every domain Caddy serves and where it comes from (panel hostings, panel own, Caddyfile or added by another app such as the CMS); warns about repeated route @id',
                            '`failover_dns_plan` checks everything Caddy serves (CMS tenants too) and separates what would be left behind from what has no DNS',
                            'MCP `domains_status`: status of every domain (registration via RDAP: active/expired/redemption/free, expiry and registrar; DNS; where it is used) with alerts for lost domains still in use and those expiring within 30 days',
                            'Suspending a hosting can also remove it from Caddy (expired or unused domain: no maintenance page nor certificates); nothing is deleted and reactivation restores it',
                            'MCP `server_profile` (role, failover, nodes, Cloudflare accounts, default target for new domains, permissions) and MCP instructions ask to read it on connect; `server_profile_set` changes the default target',
                            'MCP `cloudflare_tokens`: which Cloudflare tokens the server uses (panel and Caddy), status, short id, zones and read permissions, without showing them',
                            'MCP `mail_domain_alias`: a mail domain as synonym of another (X@alias is delivered to X@target) via catch-all @alias → @target; refuses if the alias has its own mailboxes; does not touch DNS',
                            'MCP `cloudflare_email_routing`: which domains receive mail through Cloudflare Email Routing, with rules, catch-all, MX and whether they are already in panel mail (warns when the token cannot read rules)',
                            'MCP `firewall_check_ip`: what a specific IP can do against the server (services it reaches or not and by which rule, trusted or not, banned by fail2ban), in real time',
                            'MCP `monitor_status` (status, latest values, 24 h alerts with details, open problems, collector errors) and `monitor_configure` (enable and thresholds)',
                            'MCP `dns_records` (read the zone) and `dns_record_set` (create or update A/AAAA/CNAME/TXT/MX; never deletes): plan first and, to apply, new "Allow editing Cloudflare DNS" switch in Settings → MCP (off by default)'],
                    ],
                    'fixed' => [
                        'es' => ['**Los botones de relevo (Failover, Failback, Emergencia) no hacian nada**: su JavaScript buscaba el campo de seguridad con un nombre inexistente (_token) y no enviaba la peticion. Igual el boton de verificar token de Cloudflare',
                            'En un nodo slave, la pestana Failover muestra (solo lectura, sin tokens) las cuentas de Cloudflare copiadas del master y explica que se cambian en el master',
                            'Seguridad: la pagina "Cuentas Cloudflare" ya no envia los tokens al navegador; vacio = conservar el guardado, nuevo = sustituirlo',
                            'El aviso "Exposicion publica inesperada" solo cuenta los puertos que la auditoria del cortafuegos ve abiertos a todo internet, y da por buenos los del correo en un servidor de correo (antes avisaba de MariaDB/Redis de la replica, cerrados)',
                            'La simulacion del cortafuegos consulta las listas ipset con una IP concreta (antes las daba por coincidentes)',
                            'El panel habla con la API de Cloudflare siempre por IPv4 (un token con filtro de IPs suele llevar solo las IPv4)'],
                        'en' => ['**Failover buttons (Failover, Failback, Emergency) did nothing**: their JavaScript looked up the security field by a non-existent name (_token) and never sent the request. Same for the Cloudflare token verify button',
                            'On a slave node, the Failover tab shows (read-only, no tokens) the Cloudflare accounts copied from the master and explains they are changed on the master',
                            'Security: the "Cloudflare accounts" page no longer sends tokens to the browser; empty = keep the stored one, new = replace it',
                            'The "Unexpected public exposure" alert only counts ports the firewall audit sees open to the whole internet, and accepts mail ports on a mail server (it used to flag replica MariaDB/Redis, which are closed)',
                            'Firewall simulation checks ipset lists for a specific IP (it used to assume a match)',
                            'The panel always talks to the Cloudflare API over IPv4 (a token with IP filtering usually lists only IPv4)'],
                    ],
                    'improved' => [
                        'es' => ['/domains carga al momento con el ultimo estado de DNS guardado (y su antiguedad), con icono de recargar por dominio y boton "Comprobar DNS"; antes comprobaba todos en cada visita y hacia curl ifconfig.me por dominio. Deteccion de CF Proxy por los rangos reales de Cloudflare'],
                        'en' => ['/domains loads instantly with the last stored DNS state (and its age), with a per-domain refresh icon and a "Check DNS" button; it used to check every domain on each visit and ran curl ifconfig.me per domain. CF Proxy detection by real Cloudflare ranges'],
                    ],
                ],
            ],
            [
                'version' => '1.0.261',
                'date' => '2026-10-02',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['SMTP secundario para los avisos (notify_smtp2_*): si el principal falla o rechaza (p. ej. cupo agotado) se envia por el secundario. Configurable por MCP notify_configure (contraseña desde fichero) y copiable a los nodos; notify_status muestra ultimo envio, ultimo error y enviados hoy'],
                        'en' => ['Secondary SMTP for alerts (notify_smtp2_*): if the primary fails or rejects (e.g. quota exhausted) it is sent through the secondary. Configurable via MCP notify_configure (password from a file) and copyable to nodes; notify_status shows last send, last error and sent today'],
                    ],
                    'fixed' => [
                        'es' => ['**El aviso de disco lleno se enviaba cada 5 min para siempre** (agoto el cupo diario de Sweego en una noche): ahora todos los avisos del monitor (disco, CPU, RAM, GPU) van por episodio: al empezar, repetidos como mucho cada 12 h mientras sigue (monitor_alert_repeat_hours) y otra vez si se arregla y vuelve; cada disco/GPU por separado',
                            'Tope diario de correos de aviso por panel (notify_email_daily_cap, 25): el ultimo del dia lo indica; el resto queda en el registro',
                            'Si el SMTP rechazaba un aviso se perdia sin rastro: ahora se comprueba cada paso y el error exacto queda en notify_email_last_error y en el registro (Sweego con el cupo agotado responde 552 Usage over quota). Asunto en UTF-8 y CRLF correctos',
                            'Los avisos copiados del master ya no llevan su nombre de remitente: cada nodo usa "MuseDock <hostname>"',
                            'MCP: `node` por id ya no se confunde de nodo ("1" cogia "Filemon (154)" por coincidencia parcial del nombre). Primero id/nombre exactos; la parcial nunca con numeros y, si es ambigua, pide el id'],
                        'en' => ['**The disk-full alert was emailed every 5 min forever** (it exhausted the daily Sweego quota overnight): all monitor alerts (disk, CPU, RAM, GPU) are now per episode: on start, repeated at most every 12 h while ongoing (monitor_alert_repeat_hours) and again if it clears and comes back; each disk/GPU separately',
                            'Daily cap of alert emails per panel (notify_email_daily_cap, 25): the last one of the day says so; the rest stays in the log',
                            'An SMTP rejection used to lose the alert silently: every step is now checked and the exact server error is kept in notify_email_last_error and the log (Sweego over quota answers 552 Usage over quota). Proper UTF-8 subject and CRLF',
                            'Alerts copied from the master no longer carry its sender name: each node uses "MuseDock <hostname>"',
                            'MCP: `node` by id no longer picks the wrong node ("1" matched "Filemon (154)" by partial name). Exact id/name first; partial match never for numbers and asks for the id when ambiguous'],
                    ],
                ],
            ],
            [
                'version' => '1.0.260',
                'date' => '2026-10-01',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['**Aviso cuando se rompe una replica** (cada 5 min): slot de PostgreSQL perdido o a punto, replica de PostgreSQL sin recibir, replica de MariaDB parada o muy atrasada, Redis desenganchado. Una vez por problema, repetido cada 6 h y aviso al arreglarse',
                            'MCP `notify_status` (solo lectura) y `notify_configure` (correo SMTP y/o Telegram; secretos leidos de un fichero, nunca del chat; `copy_to_nodes` copia los avisos del master a sus nodos por el canal del cluster)',
                            '`failover_preflight` avisa si el panel no puede avisar de nada y de los problemas de replica actuales'],
                        'en' => ['**Alert when a replica breaks** (every 5 min): PostgreSQL slot lost or about to be, PostgreSQL replica not receiving, MariaDB replica stopped or far behind, Redis link down. Once per issue, repeated every 6 h and notified when fixed',
                            'MCP `notify_status` (read-only) and `notify_configure` (SMTP email and/or Telegram; secrets read from a file, never from chat; `copy_to_nodes` copies the master alerts config to its nodes over the cluster channel)',
                            '`failover_preflight` warns when the panel cannot alert at all and about current replication issues'],
                    ],
                ],
            ],
            [
                'version' => '1.0.259',
                'date' => '2026-10-01',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['**La vuelta del relevo (failback) cambiaba TODOS los registros que apuntaban a la IP del servidor de relevo**, incluidos los suyos de siempre. Ahora el relevo anota en un diario cada registro que mueve y la vuelta solo devuelve esos (si siguen donde los dejo); sin diario no devuelve nada a ciegas',
                            'El cambio de DNS de un relevo solo procesaba los primeros 100 registros A por zona: ahora recorre todas las paginas',
                            'Registros con proxy de Cloudflare: se les envia TTL automatico (el unico que admiten)',
                            'Reconstruir un antiguo master como slave ya no copia las cuentas de MariaDB del otro nodo (antes --all-databases pisaba root/debian-sys-maint y el panel perdia el acceso a su MariaDB): solo bases de datos de apps',
                            '`replication_adopt` en el master guarda tambien usuario, puerto y contraseña de replicacion de MariaDB (necesarios para reconstruirlo como slave)',
                            'La copia de certificados del master al nodo ya no sustituye un certificado mas nuevo del nodo por uno mas viejo (rsync --update). Los certificados propios del nodo nunca se tocan (sin --delete)'],
                        'en' => ['**Failback switched ALL records pointing to the failover server IP**, including its own long-standing ones. Failover now journals each record it moves and failback only reverts those (if still where failover left them); without a journal nothing is reverted blindly',
                            'Failover DNS switch only processed the first 100 A records per zone: it now pages through all',
                            'Cloudflare proxied records: automatic TTL is sent (the only one they accept)',
                            'Rebuilding a former master as slave no longer copies the other node MariaDB accounts (--all-databases used to overwrite root/debian-sys-maint and the panel lost access to its MariaDB): app databases only',
                            '`replication_adopt` on the master also stores MariaDB replication user, port and password (needed to rebuild it as slave)',
                            'Certificate copy from master to node no longer replaces a newer node certificate with an older one (rsync --update). The node own certificates are never touched (no --delete)'],
                    ],
                    'added' => [
                        'es' => ['MCP `failover_dns_plan` (solo lectura): que registros A cambiaria un relevo, que dominios se mueven con ellos por CNAME, que dominios de hostings NO se moverian y el diario de lo ya movido'],
                        'en' => ['MCP `failover_dns_plan` (read-only): which A records a failover would change, which domains move with them via CNAME, which hosting domains would NOT move and the journal of what was already moved'],
                    ],
                ],
            ],
            [
                'version' => '1.0.258',
                'date' => '2026-10-01',
                'badge' => 'info',
                'changes' => [
                    'improved' => [
                        'es' => ['lsyncd reutiliza la conexion SSH con cada nodo (ControlMaster): antes abria una por tanda y carpeta (~13 logins de root por minuto en el nodo). Se aplica al regenerar la configuracion de lsyncd'],
                        'en' => ['lsyncd reuses the SSH connection to each node (ControlMaster): it used to open one per batch and folder (~13 root logins per minute on the node). Applied when the lsyncd config is regenerated'],
                    ],
                ],
            ],
            [
                'version' => '1.0.257',
                'date' => '2026-10-01',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['`replication_adopt` registra tambien la replica de MariaDB/MySQL (repl_mysql_role, IP, puerto, usuario y contraseña cifrada en el slave; master si hay hilos Binlog Dump)'],
                        'en' => ['`replication_adopt` also registers the MariaDB/MySQL replica (repl_mysql_role, IP, port, user and encrypted password on the slave; master when Binlog Dump threads exist)'],
                    ],
                    'fixed' => [
                        'es' => ['`cluster_drift` ya no da por "falta la web" las webs del master guardadas aparte por config_mirror para el relevo'],
                        'en' => ['`cluster_drift` no longer reports as missing the master sites stored aside by config_mirror for failover'],
                    ],
                ],
            ],
            [
                'version' => '1.0.256',
                'date' => '2026-10-01',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => ['**Copiar certificados a un nodo le borraba las rutas de Caddy.** Tras cada copia se ejecutaba por SSH `systemctl reload caddy` (recarga desde el Caddyfile) y, en nodos sin --resume, se perdian la ruta del panel por nombre, la del certificado de correo y las de hostings. Ahora se recarga la configuracion en marcha (GET /config/ → POST /load con must-revalidate): Caddy relee los certificados sin perder rutas'],
                        'en' => ['**Copying certificates to a node wiped its Caddy routes.** After each copy `systemctl reload caddy` ran over SSH (reload from the Caddyfile) and, on nodes without --resume, the panel name route, the mail certificate route and hosting routes were lost. The running config is now reloaded instead (GET /config/ → POST /load with must-revalidate): Caddy rereads certificates without losing routes'],
                    ],
                ],
            ],
            [
                'version' => '1.0.255',
                'date' => '2026-10-01',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => ['**El master seguia enviando y restaurando volcados de BBDD en un slave que ya replicaba de el** (la comprobacion solo miraba el rol local; en MariaDB se restauraba como root y rompia la replicacion). Ahora el master detecta por nodo las conexiones de replicacion que vienen de sus IPs (pg_stat_replication y Binlog Dump), lo recuerda (filesync_node_replica_{id}) y deja de enviarle volcados; los demas nodos siguen igual'],
                        'en' => ['**The master kept sending and restoring DB dumps onto a slave that was already replicating from it** (the check only looked at the local role; MariaDB restores ran as root and broke replication). The master now detects per node the replication connections coming from its IPs (pg_stat_replication and Binlog Dump), remembers it (filesync_node_replica_{id}) and stops sending it dumps; other nodes are unchanged'],
                    ],
                ],
            ],
            [
                'version' => '1.0.254',
                'date' => '2026-10-01',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['Tras reiniciar Caddy, el hostname de correo desaparecia de Caddy (ruta por API sin --resume) y su certificado dejaba de renovarse; ademas un segundo intento fallaba con "duplicate ID". Ahora la ruta se anade de forma idempotente y el reparador de arranque de Caddy la repone en los nodos de correo'],
                        'en' => ['After a Caddy restart the mail hostname vanished from Caddy (API route without --resume) and its certificate stopped renewing; a second attempt also failed with "duplicate ID". The route is now added idempotently and the Caddy startup repair restores it on mail nodes'],
                    ],
                ],
            ],
            [
                'version' => '1.0.253',
                'date' => '2026-10-01',
                'badge' => 'warning',
                'changes' => [
                    'fixed' => [
                        'es' => ['**config_mirror ya no toca el Caddyfile en uso del slave.** Antes escribia ahi las webs del master y cualquier reinicio de Caddy las cargaba (en Filemon, sin el token de Cloudflare, Caddy no habria arrancado). Ahora se guardan validadas en /var/lib/musedock/Caddyfile.from-master y solo se ponen al promover, si validan con el entorno real de Caddy; si no, Caddy sigue con lo suyo',
                            'Correccion automatica: en los slaves con copias anteriores, la siguiente pasada devuelve el Caddyfile en uso al propio del slave (panel actual + webs propias de antes de la primera copia), validado, con copia de seguridad y sin reiniciar Caddy'],
                        'en' => ['**config_mirror no longer touches the slave live Caddyfile.** It used to write the master sites there and any Caddy restart loaded them (on Filemon, without the Cloudflare token, Caddy would not have started). They are now stored validated in /var/lib/musedock/Caddyfile.from-master and only applied on promotion, if they validate with the real Caddy environment; otherwise Caddy keeps its own config',
                            'Self-repair: on slaves with earlier copies, the next run restores the live Caddyfile to the slave own one (current panel + own sites from before the first copy), validated, backed up and without restarting Caddy'],
                    ],
                ],
            ],
            [
                'version' => '1.0.252',
                'date' => '2026-10-01',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['`cluster_drift` avisa si el PHP por defecto del nodo es distinto del master (los crons con `php` correrian con otra version tras un relevo) y da el comando para igualarlo'],
                        'en' => ['`cluster_drift` warns when the node default PHP differs from the master (crons calling `php` would run another version after failover) and gives the command to match it'],
                    ],
                    'fixed' => [
                        'es' => ['`cluster_drift` distingue "Composer no instalado" de "instalado pero no arranca" (Composer 2.2.6 de Ubuntu con PHP 8.4 por defecto)',
                            'El aviso de `config_mirror` sobre el token de Cloudflare apunta al menu correcto (Cluster → Failover → Cuentas Cloudflare), avisa de que usa la primera cuenta y reinicia Caddy en todos los nodos, y propone copiar /etc/default/caddy'],
                        'en' => ['`cluster_drift` tells "Composer not installed" from "installed but fails to run" (Ubuntu Composer 2.2.6 with PHP 8.4 as default)',
                            'The `config_mirror` Cloudflare token warning points to the right menu (Cluster → Failover → Cloudflare accounts), warns it uses the first account and restarts Caddy on every node, and suggests copying /etc/default/caddy'],
                    ],
                ],
            ],
            [
                'version' => '1.0.251',
                'date' => '2026-10-01',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'Republicación de 1.0.250 sin cambios.',
                    ],
                ],
            ],
            [
                'version' => '1.0.250',
                'date' => '2026-10-01',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['`config_mirror` rechazaba el Caddyfile con "API token \'\' appears invalid": caddy validate se lanzaba sin el entorno del servicio caddy. Ahora carga EnvironmentFile/Environment de caddy (por el entorno del proceso, el token no sale en ps)',
                            'Si el Caddyfile usa una variable {env.…} que el Caddy del slave no tiene, valida el resto y avisa de que tras un relevo esas webs no renovarian certificados'],
                        'en' => ['`config_mirror` rejected the Caddyfile with "API token \'\' appears invalid": caddy validate ran without the caddy service environment. It now loads caddy EnvironmentFile/Environment (through the process environment, the token never shows in ps)',
                            'If the Caddyfile uses an {env.…} variable the slave Caddy lacks, it validates the rest and warns that after failover those sites could not renew certificates'],
                    ],
                ],
            ],
            [
                'version' => '1.0.249',
                'date' => '2026-10-01',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['`config_mirror` ya copia el Caddyfile aunque una web escriba su log en la carpeta logs/ del hosting (en el slave caddy no podia escribir y caddy validate fallaba): valida con esos logs en /tmp y, al aplicar, da permiso de escritura a caddy (ACL, sin cambiar el dueño)'],
                        'en' => ['`config_mirror` now copies the Caddyfile even when a site logs into the hosting logs/ folder (on the slave caddy could not write and caddy validate failed): it validates with those logs in /tmp and, on apply, grants caddy write access (ACL, owner unchanged)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.248',
                'date' => '2026-09-30',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['"Igualar modulos" de Caddy fallaba en Ubuntu 22.04 ("No se pudo instalar/encontrar xcaddy"): el Go de apt (1.18) es demasiado viejo. Ahora instala el Go oficial en /usr/local/go si falta o es anterior a 1.21, compila con GOTOOLCHAIN=auto y, si hace falta, descarga el binario de xcaddy de GitHub'],
                        'en' => ['Caddy "Match modules" failed on Ubuntu 22.04 ("could not install/find xcaddy"): apt Go (1.18) is too old. It now installs official Go in /usr/local/go when missing or older than 1.21, builds with GOTOOLCHAIN=auto and, if needed, downloads the xcaddy binary from GitHub'],
                    ],
                ],
            ],
            [
                'version' => '1.0.247',
                'date' => '2026-09-30',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['`config_mirror` ya no copia un pool de PHP que chocaria con otro pool del slave (mismo nombre o socket con otro fichero): PHP-FPM no habria podido arrancar'],
                        'en' => ['`config_mirror` no longer copies a PHP pool that would clash with another slave pool (same name or socket in another file): PHP-FPM would not have started'],
                    ],
                ],
            ],
            [
                'version' => '1.0.246',
                'date' => '2026-09-30',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['`config_mirror` no funcionaba en slaves unidos por el metodo antiguo (sin el master registrado como nodo): ahora usa la IP de los latidos del master y el token propio del slave'],
                        'en' => ['`config_mirror` did not work on slaves joined the old way (master not registered as a node): it now uses the master heartbeat IP and the slave own token'],
                    ],
                ],
            ],
            [
                'version' => '1.0.245',
                'date' => '2026-09-30',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            '**Carpetas extra en la copia de ficheros (MCP `filesync_extra_paths`):** copiar con lsyncd apps que viven fuera de /var/www (p. ej. /opt/app) solo a los nodos elegidos; solo /opt, /srv o /home y nunca el propio panel',
                            '**`config_mirror` copia los servicios systemd propios del master:** parados y deshabilitados en el slave, verificados, y habilitados al promover',
                        ],
                        'en' => [
                            '**Extra folders in file sync (MCP `filesync_extra_paths`):** copy with lsyncd apps living outside /var/www (e.g. /opt/app) only to the chosen nodes; only /opt, /srv or /home and never the panel itself',
                            '**`config_mirror` copies the master custom systemd services:** stopped and disabled on the slave, verified, and enabled on promotion',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.244',
                'date' => '2026-09-30',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => ['**Boton "Entendido" en el aviso del firewall del dashboard** (solo avisos, no criticos): se oculta hasta que aparezca un problema distinto'],
                        'en' => ['**"Got it" button on the dashboard firewall alert** (warnings only, not critical): hidden until a different issue appears'],
                    ],
                    'improved' => [
                        'es' => ['El aviso de reglas de iptables repetidas explica las causas posibles sin dar una por hecha'],
                        'en' => ['The repeated iptables rules warning lists the possible causes without assuming one'],
                    ],
                ],
            ],
            [
                'version' => '1.0.243',
                'date' => '2026-09-30',
                'badge' => 'danger',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '**El panel respondia 421 en servidores donde el 443 y el 8444 comparten servidor de Caddy** (Filemon; introducido en 1.0.232): la ruta del 443 atrapaba las peticiones al panel. Ahora solo actua sobre lo que llega de verdad por el 443 (puerto local), y `https://dominio/` sin puerto vuelve a redirigir al panel',
                            'El aviso "ufw activo junto a iptables" solo sale si hay reglas duplicadas; si no, es informativo y no aparece en el dashboard',
                            'Aviso del firewall en el dashboard: texto legible (antes gris sobre amarillo)',
                        ],
                        'en' => [
                            '**The panel answered 421 on servers where 443 and 8444 share a Caddy server** (Filemon; introduced in 1.0.232): the 443 route caught panel requests. It now only applies to what really arrives on 443 (local port), and `https://domain/` without a port redirects to the panel again',
                            'The "ufw active alongside iptables" warning only shows when there are duplicated rules; otherwise it is informational and not shown on the dashboard',
                            'Firewall alert on the dashboard: readable text (was grey on yellow)',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.242',
                'date' => '2026-09-30',
                'badge' => 'info',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`config_mirror` muestra que lineas del Caddyfile se anadirian y quitarian antes de aplicar (sin secretos)',
                            '`firewall_audit` identifica el puerto de WireGuard del kernel',
                        ],
                        'en' => [
                            '`config_mirror` shows which Caddyfile lines would be added and removed before applying (no secrets)',
                            '`firewall_audit` identifies the kernel WireGuard port',
                        ],
                    ],
                    'fixed' => [
                        'es' => ['`hosting_php_settings` devolvia valores vacios en cuentas sin pool propio (como muserelay.com, que usa www.conf); ahora lo explica'],
                        'en' => ['`hosting_php_settings` returned empty values for accounts without their own pool (like muserelay.com, which uses www.conf); it now explains it'],
                    ],
                ],
            ],
            [
                'version' => '1.0.241',
                'date' => '2026-09-30',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            '**El slave copia la configuracion del sistema del master (MCP `config_mirror`):** programas de supervisor, tareas cron, webs fijas del Caddyfile y pools de PHP-FPM, adaptados al papel de reserva (apagados), verificados antes de aplicar y sin borrar nada. Cada 5 minutos si se activa. Generico para cualquier pareja master/slave',
                            '**Al promover se enciende lo copiado y al degradar se apaga** (supervisor con su autostart original, crons y Caddy), antes de los scripts de relevo',
                            '**MCP `hosting_php_settings`:** consultar o cambiar los limites de PHP de un hosting, comprobando PHP-FPM antes de recargar',
                            '**Auditoria del firewall (MCP `firewall_audit`) y aviso en el dashboard:** simula una conexion desde internet a cada puerto en escucha y dice si esta abierto a todos, solo a ciertas IPs o cerrado; avisa de servicios sensibles expuestos, IPv6 sin proteger, reglas que aceptan todo, IPs con acceso total no autorizadas, Docker y ufw. Se revisa cada 15 minutos',
                        ],
                        'en' => [
                            '**The slave copies the master system config (MCP `config_mirror`):** supervisor programs, cron tasks, static Caddyfile sites and PHP-FPM pools, adapted to the standby role (off), verified before applying and never deleting anything. Every 5 minutes when enabled. Generic for any master/slave pair',
                            '**On promotion the copied config is switched on and on demotion switched off** (supervisor with its original autostart, crons and Caddy), before the failover scripts',
                            '**MCP `hosting_php_settings`:** view or change a hosting PHP limits, checking PHP-FPM before reloading',
                            '**Firewall audit (MCP `firewall_audit`) and dashboard alert:** simulates a connection from the internet to each listening port and reports whether it is open to everyone, only to some IPs or closed; flags exposed sensitive services, unprotected IPv6, accept-all rules, untrusted IPs with full access, Docker and ufw. Checked every 15 minutes',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            '`cluster_drift` daba una falsa diferencia de hostings: en el master contaba hostings y en el nodo hostings + alias. Ahora compara lo mismo en los dos lados',
                            '**Los limites de PHP de algunas cuentas no se podian ver ni cambiar** (el panel suponia que el pool se llama {usuario}.conf; musedock.com usa musedock.conf). Ahora se busca el pool por su usuario',
                        ],
                        'en' => [
                            '`cluster_drift` reported a false hosting difference: it counted hostings on the master and hostings + aliases on the node. It now compares the same metric on both sides',
                            '**Some accounts PHP limits could not be viewed or changed** (the panel assumed the pool is named {user}.conf; musedock.com uses musedock.conf). The pool is now found by its user',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.240',
                'date' => '2026-09-30',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            '**MCP `cluster_drift` (vigilante de diferencias):** compara el master con cada nodo (supervisor, systemd propios, cron, webs del Caddyfile, PHP y extensiones, Node, paquetes relevantes, hostings) y dice en llano que falta o es distinto. Generico para cualquier pareja master/slave',
                            'Accion de cluster `clone-inventory`: el master obtiene el inventario completo del nodo por la API del cluster',
                        ],
                        'en' => [
                            '**MCP `cluster_drift` (drift watcher):** compares the master with each node (supervisor, custom systemd units, cron, Caddyfile sites, PHP and extensions, Node, relevant packages, hostings) and explains in plain words what is missing or different. Generic for any master/slave pair',
                            'Cluster action `clone-inventory`: the master gets the full node inventory through the cluster API',
                        ],
                    ],
                    'improved' => [
                        'es' => ['El inventario reconoce las tareas cron desactivadas a proposito en un slave (`#MUSEDOCK-OFF#`, `.disabled`)'],
                        'en' => ['The inventory recognises cron tasks intentionally disabled on a slave (`#MUSEDOCK-OFF#`, `.disabled`)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.239',
                'date' => '2026-09-30',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'Republicación de 1.0.238 sin cambios.',
                    ],
                ],
            ],
            [
                'version' => '1.0.238',
                'date' => '2026-09-30',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            '**MCP `filesync_configure`:** activa la copia de ficheros de los hostings a los nodos (clave SSH, prueba de conexion antes de cambiar nada, lsyncd). Con lsyncd cada cambio llega a los ~15 s, en espejo; opcion de copiar tambien `.git` y `node_modules` para clones exactos',
                            '**MCP `filesync_status`:** estado de la copia de ficheros (modo, destinos, exclusiones, salud de lsyncd y su log)',
                        ],
                        'en' => [
                            '**MCP `filesync_configure`:** enables copying hosting files to the nodes (SSH key, connection test before changing anything, lsyncd). With lsyncd each change arrives in ~15 s, as a mirror; option to also copy `.git` and `node_modules` for exact clones',
                            '**MCP `filesync_status`:** file copy status (mode, targets, excludes, lsyncd health and log)',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.237',
                'date' => '2026-09-30',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => ['**Al sincronizar, el slave podia crear rutas de Caddy para dominios que el master no sirve** (dato viejo `caddy_route_id` y reconstruccion de rutas al sincronizar alias). Ahora el master indica si de verdad sirve el dominio y el slave solo toca Caddy en ese caso, sin duplicar lo que ya sirve un bloque fijo del Caddyfile'],
                        'en' => ['**When syncing, the slave could create Caddy routes for domains the master does not serve** (stale `caddy_route_id` and route rebuild on alias sync). The master now says whether it really serves the domain and the slave only touches Caddy in that case, without duplicating what a static Caddyfile block already serves'],
                    ],
                ],
            ],
            [
                'version' => '1.0.236',
                'date' => '2026-09-30',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            '**MCP `cluster_sync_hostings`:** lo mismo que "Sincronizar Todo" (crea o adopta cada hosting en el slave, con alias y BD registradas), tambien para un solo dominio. Nunca borra nada en el nodo',
                            '**MCP `cluster_queue`:** estado de la cola del cluster y ultimas operaciones con su error, para ver por que algo no llega a un slave',
                        ],
                        'en' => [
                            '**MCP `cluster_sync_hostings`:** same as "Sync All" (creates or adopts each hosting on the slave, with aliases and registered DBs), also for a single domain. It never deletes anything on the node',
                            '**MCP `cluster_queue`:** cluster queue status and latest operations with their error, to see why something does not reach a slave',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.235',
                'date' => '2026-09-30',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            '**Un master que vuelve tras un relevo se aisla solo (anti split-brain):** si otro nodo se promovio despues que el, sus BD de clientes pasan a solo lectura y se ejecutan los scripts demote.d; el panel sigue accesible. Se comprueba al arrancar (antes que Caddy y supervisor) y cada minuto',
                            '**El slave adopta los hostings que ya tiene:** si existe el usuario con el mismo UID y su carpeta, solo los registra en su panel (sin crear usuario, pool, chown ni rutas duplicadas). "Sincronizar Todo" es seguro en un slave clonado',
                        ],
                        'en' => [
                            '**A master returning after a failover fences itself (anti split-brain):** if another node was promoted later, its client DBs go read-only and demote.d scripts run; the panel stays reachable. Checked at boot (before Caddy and supervisor) and every minute',
                            '**The slave adopts hostings it already has:** if the user with the same UID and its folder exist, it only registers them in its panel (no user, pool, chown or duplicate routes). "Sync All" is safe on a cloned slave',
                        ],
                    ],
                    'improved' => [
                        'es' => ['**Margen del failover por defecto: 5 fallos seguidos (~5 min), antes 3**, para que un reinicio normal del proveedor no provoque un relevo'],
                        'en' => ['**Default failover margin: 5 consecutive failures (~5 min), was 3**, so a normal provider reboot does not trigger a failover'],
                    ],
                    'fixed' => [
                        'es' => ['La reconciliacion del cluster-worker nunca veia el estado del slave (leia la respuesta en la clave equivocada)'],
                        'en' => ['The cluster-worker reconciliation never saw the slave state (it read the response under the wrong key)'],
                    ],
                ],
            ],
            [
                'version' => '1.0.234',
                'date' => '2026-09-30',
                'badge' => 'danger',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '**Dos paneles de un cluster se bloqueaban entre si y se marcaban como caidos:** el panel atendia las peticiones de una en una. Ahora arranca con 4 procesos (`PHP_CLI_SERVER_WORKERS=4`): una peticion lenta ya no bloquea las demas',
                            '**El latido sobrescribia la IP del master:** el master se apuntaba a su slave como master, y en el slave la IP publica que vigila el failover se cambiaba por la de la VPN. Ahora el master no la toca y la publica no se sustituye; la de la VPN se guarda aparte para correo y BD',
                            '**La cola del cluster se llenaba de operaciones fallidas cada minuto** cuando el slave no tenia los mismos hostings ("not found on slave"). Ahora se reenvia como mucho cada 30 minutos por nodo',
                            '`replication_adopt` mostraba `[REDACTED]` en vez de decir de donde lee la contrasena',
                        ],
                        'en' => [
                            '**Two cluster panels blocked each other and were marked as down:** the panel served one request at a time. It now starts with 4 workers (`PHP_CLI_SERVER_WORKERS=4`): a slow request no longer blocks the rest',
                            '**The heartbeat overwrote the master IP:** the master recorded its slave as its master, and on the slave the public IP watched by failover was replaced by the VPN one. The master no longer touches it and a public IP is not replaced; the VPN IP is stored separately for mail and DB',
                            '**The cluster queue filled up with failed operations every minute** when the slave lacked the same hostings ("not found on slave"). It is now re-sent at most every 30 minutes per node',
                            '`replication_adopt` showed `[REDACTED]` instead of where it reads the password from',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.233',
                'date' => '2026-09-30',
                'badge' => 'danger',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '**Las herramientas MCP de escritura no se ejecutaban con `apply=true`** ("Nodo \'\' no encontrado"): la etiqueta de auditoria se usaba tambien para decidir si la llamada era local. Afectaba a todas, incluidas las de correo. No se aplicaba nada; ahora funcionan',
                        ],
                        'en' => [
                            '**MCP write tools did not run with `apply=true`** ("Node \'\' not found"): the audit label was also used to decide whether the call was local. It affected all of them, mail tools included. Nothing was applied; they work now',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.232',
                'date' => '2026-09-30',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '**Panel en blanco en Chrome en servidores con webs en el 443:** Chrome reutilizaba la conexion HTTP/3 del 443 para pedir el panel del 8444 y Caddy respondia vacio. Ahora responde 421 (Misdirected Request) y Chrome reintenta por el 8444. El panel NO se sirve por el 443, para no saltarse el firewall del 8444',
                            '**El actualizador generaba un Caddyfile invalido y volvia a poner el anterior** (introducido en 1.0.231: las opciones globales con llaves anidadas se cortaban en la primera `}`). El extractor cuenta llaves de verdad; probado con cinco Caddyfiles reales, validos y estables',
                        ],
                        'en' => [
                            '**Blank panel in Chrome on servers with sites on 443:** Chrome reused the 443 HTTP/3 connection to request the panel on 8444 and Caddy answered empty. It now answers 421 (Misdirected Request) and Chrome retries on 8444. The panel is NOT served on 443, so the 8444 firewall is not bypassed',
                            '**The updater generated an invalid Caddyfile and restored the previous one** (introduced in 1.0.231: global options with nested braces were cut at the first `}`). The extractor now really counts braces; tested with five real Caddyfiles, valid and stable',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.231',
                'date' => '2026-09-30',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            '**Unir dos paneles desde el MCP sin secretos en el chat:** `cluster_pairing_open` en el master (ventana de 30 min), `cluster_pair_request` en el slave (devuelve un codigo) y `cluster_pair_approve` en el master con ese codigo. Los tokens viajan por TLS de panel a panel',
                            'El endpoint publico `/api/pair/request` responde 404 con la ventana cerrada, limita solicitudes por IP y no da acceso a nada sin la aprobacion en el master',
                        ],
                        'en' => [
                            '**Join two panels from the MCP with no secrets in the chat:** `cluster_pairing_open` on the master (30 min window), `cluster_pair_request` on the slave (returns a code) and `cluster_pair_approve` on the master with that code. Tokens travel over TLS panel to panel',
                            'The public `/api/pair/request` endpoint returns 404 while the window is closed, rate-limits by IP and grants nothing without approval on the master',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            '**El actualizador rechazaba un Caddyfile valido** ("no PEM block found"): validaba como root con la CA interna de root, que en Filemon estaba danada. Ahora valida como el usuario caddy y con su almacen, igual que el servicio',
                            '**Panel en blanco en el navegador:** el puerto del panel ya no ofrece HTTP/3, que tras cambios en caliente de Caddy podia devolver respuestas vacias. Las webs del 443 no cambian',
                        ],
                        'en' => [
                            '**The updater rejected a valid Caddyfile** ("no PEM block found"): it validated as root with root\'s internal CA, which was corrupted on Filemon. It now validates as the caddy user with its own storage, like the service',
                            '**Blank panel page in the browser:** the panel port no longer offers HTTP/3, which could return empty responses after live Caddy config changes. Sites on 443 are unchanged',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.230',
                'date' => '2026-09-30',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            '**NOVEDAD — el MCP gestiona cluster y failover:** primer paso para montar un slave completo desde Claude, ChatGPT o VS Code. Mismo protocolo que el correo: plan primero y se aplica solo con tu confirmacion',
                            '**`failover_preflight`** (lectura): dice en llano que falta para que un relevo funcione (nodos y testigos, servidores de failover, Cloudflare, replicas de PostgreSQL y Redis, simulacion de la promocion)',
                            '**`replication_adopt`**: registra en el panel una replica de PostgreSQL que ya funciona, sin tocar datos; la contrasena de replica se guarda cifrada y nunca se devuelve',
                            '**`failover_configure`**: define primario y servidor de relevo con IPs publicas y el modo (manual, semiauto, auto) y lo propaga a los slaves. **`cluster_node_services`**: nodo web, mail o ambos',
                            '**Redis en el relevo:** al promover un slave, Redis pasa de replica a principal y queda guardado para que un reinicio no lo revierta',
                            '**Scripts de relevo:** el panel ejecuta los scripts de root de `/etc/musedock/hooks/promote.d` al promover y `demote.d` al degradar (IP flotante, supervisor, crons...). Solo ficheros de root sin escritura para otros, 120 s maximo cada uno, y `failover_preflight` avisa de los que no se ejecutarian',
                        ],
                        'en' => [
                            '**NEW — the MCP manages cluster and failover:** first step towards building a full slave from Claude, ChatGPT or VS Code. Same protocol as mail: plan first, applied only after your confirmation',
                            '**`failover_preflight`** (read-only): explains in plain words what is missing for a failover to work (nodes and witnesses, failover servers, Cloudflare, PostgreSQL and Redis replicas, promotion simulation)',
                            '**`replication_adopt`**: registers an already running PostgreSQL replica in the panel without touching data; the replication password is stored encrypted and never returned',
                            '**`failover_configure`**: sets primary and failover server with public IPs and the mode (manual, semiauto, auto) and pushes it to slaves. **`cluster_node_services`**: node is web, mail or both',
                            '**Redis in failover:** when a slave is promoted, Redis goes from replica to primary and it is persisted so a restart does not revert it',
                            '**Failover hooks:** the panel runs root scripts from `/etc/musedock/hooks/promote.d` on promotion and `demote.d` on demotion (floating IP, supervisor, crons...). Only root-owned files not writable by others, 120 s max each, and `failover_preflight` flags any that would not run',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            '**Un slave con varias IPs podia no promoverse nunca:** la eleccion solo miraba la primera IP de `hostname -I`. Ahora compara todas',
                            '**Configurar el failover en el master podia borrar la cuenta de Cloudflare del slave** (el master enviaba su lista vacia). Sin ese token, el slave no habria podido cambiar el DNS en un relevo',
                            '**Degradar a slave ya no toca la base de datos del panel** ni MySQL si nunca estuvo en replica. Antes lo intentaba y solo lo frenaba una comprobacion de version',
                            'El inventario MCP muestra los detalles de un PostgreSQL en replica (`online,recovery`), sus slots, a quien sigue y su retraso',
                        ],
                        'en' => [
                            '**A slave with several IPs could never promote:** the election only looked at the first IP from `hostname -I`. It now compares all of them',
                            '**Configuring failover on the master could wipe the slave\'s Cloudflare account** (the master pushed its empty list). Without that token the slave could not have switched DNS in a failover',
                            '**Demoting to slave no longer touches the panel database**, nor MySQL if it was never replicated. It used to try, stopped only by a version check',
                            'The MCP inventory shows a PostgreSQL replica (`online,recovery`) with its slots, upstream and lag',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.229',
                'date' => '2026-09-29',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'El inventario MCP no mostraba la version de Composer: como root, Composer se paraba a preguntar si continuar y la consulta volvia vacia',
                        ],
                        'en' => [
                            'The MCP inventory did not show the Composer version: as root, Composer stopped to ask whether to continue and the query came back empty',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.228',
                'date' => '2026-09-29',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '**Inventario MCP completo truncado a 60 KB** (se perdian las secciones de red y Caddy): en la vista completa, los paquetes apt y las extensiones de PHP se resumen, y los workers identicos (Horizon, Octane) se agrupan en una fila',
                            '**El puerto de Octane salia sin programa de supervisor:** ahora se busca en los procesos padre (`via_parent_pid`)',
                            'El checklist nombra todas las variables del `.env` que dependen del servidor, no solo las 8 primeras',
                        ],
                        'en' => [
                            '**Full MCP inventory truncated at 60 KB** (network and Caddy sections were lost): in the full view, apt packages and PHP extensions are summarised and identical workers (Horizon, Octane) are grouped in one row',
                            '**The Octane port showed no supervisor program:** it is now looked up in the parent processes (`via_parent_pid`)',
                            'The checklist names every server-dependent `.env` variable, not just the first 8',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.227',
                'date' => '2026-09-29',
                'badge' => 'info',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '**MCP `clone_inventory` rehecho para preparar slaves exactos:** dice QUIEN arranca cada proceso (supervisor, systemd, PM2, cron o "a mano", que no sobrevive a un reinicio), lee los programas de supervisor y los drop-ins de systemd, localiza las apps propias (git, lo que no esta en git como `vendor` o `public/build`, variables del `.env` que apuntan a este servidor, solo nombres) y muestra el contenido de los crons (enmascarado)',
                            '**Bases de datos:** PostgreSQL con version, `listen_addresses` configurado frente a lo que escucha de verdad (detecta el caso "arranco antes que la VPN"), reglas remotas de `pg_hba` y replicas; MySQL por `debian.cnf`; Redis con rol, replicas, bind y persistencia',
                            '**Runtime y red:** extensiones de PHP por version, Node/npm globales, paquetes apt instalados a mano, modulos no estandar de Caddy y sus certificados, WireGuard (sin claves), firewall y ficheros de `/etc` que citan IPs de este servidor',
                            'Incluye un **checklist en lenguaje llano** (procesos arrancados a mano, puertos abiertos a todas las interfaces, servicios fallidos, .env que dependen del servidor...) y el argumento `section` para pedir una sola parte y comparar dos servidores',
                        ],
                        'en' => [
                            '**MCP `clone_inventory` rebuilt to prepare exact slaves:** it tells WHO starts each process (supervisor, systemd, PM2, cron or "by hand", which does not survive a reboot), reads supervisor programs and systemd drop-ins, finds custom apps (git, what is not in git such as `vendor` or `public/build`, `.env` variables pointing at this server, names only) and shows cron contents (masked)',
                            '**Databases:** PostgreSQL with version, configured `listen_addresses` vs what it really listens on (catches the "started before the VPN" case), remote `pg_hba` rules and replicas; MySQL via `debian.cnf`; Redis with role, replicas, bind and persistence',
                            '**Runtime and network:** PHP extensions per version, Node/global npm, manually installed apt packages, non-standard Caddy modules and certificates, WireGuard (no keys), firewall and `/etc` files that mention this server\'s IPs',
                            'Includes a **plain-language checklist** (processes started by hand, ports bound to all interfaces, failed services, server-dependent .env files...) and a `section` argument to request a single part and compare two servers',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'El inventario mostraba MySQL sin bases de datos (no usaba `debian.cnf`), atribuia el puerto del panel al proceso `ss` y contaba las unidades `snap.*` como servicios propios',
                        ],
                        'en' => [
                            'The inventory showed MySQL with no databases (it did not use `debian.cnf`), attributed the panel port to the `ss` process and counted `snap.*` units as custom services',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.226',
                'date' => '2026-09-29',
                'badge' => 'danger',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '**Hotfix 1.0.225 — el reparador de Caddy fallaba al arrancar** (`Undefined constant "apps"`): en tres lineas se habian perdido las comillas de las rutas de Caddy al generar el codigo. `php -l` no lo detecta porque es PHP valido; solo falla al ejecutarse. Corregido y probado ejecutandolo contra un Caddy real',
                            '**El reparador se ejecutaba como usuario caddy** y no podia leer el `.env` del panel. El drop-in usa ahora `ExecStartPost=-+…`: el reparador corre como root y un fallo sigue sin tumbar Caddy',
                        ],
                        'en' => [
                            '**Hotfix 1.0.225 — the Caddy repair hook failed on startup** (`Undefined constant "apps"`): quotes around Caddy paths were lost in three lines when the code was generated. `php -l` cannot catch it because it is valid PHP; it only fails at runtime. Fixed and tested by running it against a real Caddy',
                            '**The repair hook ran as the caddy user** and could not read the panel `.env`. The drop-in now uses `ExecStartPost=-+…`: the hook runs as root and a failure still cannot take Caddy down',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.225',
                'date' => '2026-09-29',
                'badge' => 'danger',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '**CRITICO — el panel borraba configuracion de Caddy:** en la API de Caddy, PATCH sustituye el objeto entero (no fusiona). `PATCH srv0 {listen}` dejaba srv0 sin rutas, `PATCH servers` borraba los demas servers y `PATCH apps` todas las apps. Fue la causa real del incidente de agosto y de la caida de Caddy en obelix con 1.0.224. Ahora el panel escribe solo la hoja exacta y crea lo que falta sin tocar lo de al lado (10 PATCH peligrosos eliminados, probado contra un Caddy real)',
                            '**El reparador de Caddy ya no puede tumbar Caddy:** si falla tras tocar la configuracion y se perdieron webs, revierte a la foto inicial; y en systemd un fallo del reparador ya no marca Caddy como fallido',
                        ],
                        'en' => [
                            '**CRITICAL — the panel was wiping Caddy config:** in the Caddy API, PATCH replaces the whole object (it does not merge). `PATCH srv0 {listen}` left srv0 with no routes, `PATCH servers` wiped the other servers and `PATCH apps` every app. This was the real cause of the August incident and of Caddy going down on obelix with 1.0.224. The panel now writes only the exact leaf and creates what is missing without touching siblings (10 dangerous PATCHes removed, tested against a real Caddy)',
                            '**The Caddy repair hook can no longer take Caddy down:** if it fails after touching the config and sites were lost, it reverts to the initial snapshot; and a repair failure no longer marks Caddy as failed in systemd',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.224',
                'date' => '2026-09-29',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            '**Servidor MCP (fase 1, solo lectura):** un asistente de IA (Claude Code, VS Code…) puede consultar el panel con 11 herramientas: estado del servidor y del cluster, servicios, failover, hostings, correo, certificados TLS, hosts de Caddy y un inventario para clonar un slave exacto (incluido lo que el panel no gestiona). Por HTTP (`/api/mcp`, token Bearer) o por SSH (`bin/mcp-stdio.php`). Apagado por defecto; token guardado solo como hash; fallos de token vigilados por fail2ban; filtro de secretos en todas las salidas. Se configura en Ajustes → MCP',
                            '**MCP - paquete de correo:** con el interruptor "Permitir acciones que modifican" (apagado por defecto) la IA puede crear un dominio de correo con DKIM, publicar MX/SPF/DKIM/DMARC en Cloudflare, crear buzones y alias, y verificarlo todo (DNS publico, clave DKIM completa y opendkim-testkey). Siempre devuelve primero un plan y solo ejecuta con apply; nunca se reenvia a otros nodos; las contrasenas generadas se ven solo en Ajustes → MCP. El SPF existente se amplia, nunca se sustituye',
                        ],
                        'en' => [
                            '**MCP server (phase 1, read-only):** an AI assistant (Claude Code, VS Code…) can query the panel with 11 tools: server and cluster status, services, failover, hostings, mail, TLS certificates, Caddy hosts and an inventory to clone an exact slave (including what the panel does not manage). Over HTTP (`/api/mcp`, Bearer token) or SSH (`bin/mcp-stdio.php`). Off by default; token stored only as a hash; token failures watched by fail2ban; secrets filtered from all output. Configured in Settings → MCP',
                            '**MCP mail pack:** with the "Allow actions that modify" switch (off by default) the AI can create a mail domain with DKIM, publish MX/SPF/DKIM/DMARC to Cloudflare, create mailboxes and aliases, and verify everything (public DNS, full DKIM key and opendkim-testkey). It always returns a plan first and only runs with apply; never forwarded to other nodes; generated passwords are shown only in Settings → MCP. Existing SPF is extended, never replaced',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            '**Mail → general: de ~3,3 s a ~0,15 s.** La pagina releia en cada visita las ultimas 20.000 lineas de `mail.log` para las estadisticas de envio (3,1 s). Ahora solo lee de BD, y la importacion del log la hace un cron en segundo plano cada minuto, de forma incremental (solo las lineas nuevas)',
                            '**Mail → dominio:** la tarjeta de registros DNS pasa a ancho completo debajo de la ficha del dominio. Los nombres ya no se parten letra a letra y el valor usa todo el ancho disponible; copiar sigue copiando el valor completo',
                            '**Confirmacion con modal al borrar** dominio, buzon o alias. Antes borrar un alias no pedia confirmacion. El modal indica que se borra y sus consecuencias (con aviso especial si es el catch-all)',
                            '**Editar buzon: doble campo de contrasena** con boton de ojo en cada uno y validacion en vivo (minimo 8 y que coincidan), comprobada tambien en el servidor',
                        ],
                        'en' => [
                            '**Mail → general: from ~3.3 s to ~0.15 s.** The page re-read the last 20,000 lines of `mail.log` on every visit for the delivery stats (3.1 s). It now reads only from the DB, and log ingestion runs in a background cron every minute, incrementally (new lines only)',
                            '**Mail → domain:** the DNS records card now spans the full width below the domain details. Names no longer break letter by letter and the value uses all available width; copy still copies the full value',
                            '**Confirmation modal before deleting** a domain, mailbox or alias. Deleting an alias previously asked for no confirmation. The modal states what is deleted and the consequences (with a special warning for the catch-all)',
                            '**Edit mailbox: double password field** with an eye button on each and live validation (min 8 and matching), also checked server-side',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            '**Cloudflare: el panel solo veia las 50 primeras zonas de cada cuenta.** La cuenta Screen Art Films tiene 83: 33 dominios (entre ellos screenart.es y screenartfilms.es) eran invisibles, y en un failover no se habrian repuntado al slave. Ahora se leen todas las paginas de la API (listAllZones) en la lista guardada, el alta de cuentas y Ajustes → Cloudflare DNS, y bin/update.sh refresca la lista automaticamente al actualizar cada nodo',
                            '**Editar un buzon daba error 500 y no guardaba nada:** con el autorespondedor desmarcado se enviaba `false` a una columna booleana y PDO lo manda como cadena vacia, que PostgreSQL rechaza. Corregido en `Database::query` (false se envia como "0"); arregla tambien el mismo fallo latente en `can_send` y cualquier otra escritura con `false`',
                        ],
                        'en' => [
                            '**Cloudflare: the panel only saw the first 50 zones of each account.** The Screen Art Films account has 83: 33 domains (including screenart.es and screenartfilms.es) were invisible and would not have been repointed to the slave during a failover. All API pages are now read (listAllZones) for the stored list, account setup and Settings → Cloudflare DNS, and bin/update.sh refreshes the list automatically on every node update',
                            '**Editing a mailbox returned a 500 and saved nothing:** with the autoresponder unchecked, `false` was sent to a boolean column and PDO sends it as an empty string, which PostgreSQL rejects. Fixed in `Database::query` (false is sent as "0"); also fixes the same latent bug in `can_send` and any other write of `false`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.223',
                'date' => '2026-09-29',
                'badge' => 'success',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '**El regenerador de Caddyfile de `bin/update.sh` producia un fichero invalido** (aviso "Generated Caddyfile failed validation... server block without any key... must be first") y restauraba el anterior. El `awk` detectaba el bloque global de opciones con `NR<=5`, pero la cabecera de comentarios empuja el `{` global a la linea 6, asi que no lo eliminaba y lo re-pegaba tras el bloque del panel como bloque sin etiqueta no-primero. Ahora se detecta como el primer bloque `{` sin etiqueta sea cual sea la linea. Impacto previo bajo (Caddy conservaba su config al restaurar), pero la regeneracion del bloque TLS del panel quedaba inutilizada',
                        ],
                        'en' => [
                            '**The `bin/update.sh` Caddyfile regenerator produced an invalid file** ("Generated Caddyfile failed validation... server block without any key... must be first") and restored the previous one. The `awk` detected the global options block with `NR<=5`, but the comment header pushes the global `{` to line 6, so it was not stripped and got re-appended after the panel block as an unlabeled non-first block. It is now detected as the first unlabeled `{` block regardless of line number. Prior impact was low (Caddy kept its config on restore), but the panel TLS-block regeneration was broken',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.222',
                'date' => '2026-09-28',
                'badge' => 'success',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '**Caddy: TLS de un dominio caia tras el reparador (incidente 14-sep).** El hook de reparacion hacia DELETE de TODAS las politicas TLS + rebuild desde cero en cada ejecucion; con inputs CF transitoriamente incompletos, un host se quedaba sin politica aplicable y el handshake devolvia "no peer certificate" aunque la ruta existiera. Ahora `patchTlsPolicies()` es idempotente (no toca nada si no cambia) y usa un reemplazo atomico (sin la ventana del DELETE). Ademas el reparador verifica end-to-end, con un handshake SNI local, que cada host que servia certificado ANTES siga sirviendolo DESPUES; si no, revierte al snapshot previo y avisa',
                            '**WordPress devolvia 502 intermitente:** el worker de PHP-FPM segfaulteaba al instante por el JIT de OPcache (`opcache.jit`), que tiene crashes conocidos con WordPress y no aporta en cargas web. `bin/update.sh` ahora desactiva el JIT en todos los PHP-FPM (drop-in `99-musedock-opcache.ini`) y reinicia el FPM; OPcache normal sigue activo',
                            '**Renovacion del certificado del correo:** el servidor de correo reutiliza el wildcard `*.musedock.com` que Caddy renueva solo. Una incoherencia de rutas podia dejar Postfix/Dovecot apuntando a un cert desincronizado tras una renovacion. Ahora `ensureMailCertViaCaddy()` escribe siempre el par estable `/etc/mail-certs/mail.crt` + `mail.key` como canonico (mas las copias por hostname por compatibilidad), y el cron de sincronizacion (`17 */6 * * *`) refresca ambos y recarga Postfix+Dovecot en cada renovacion',
                        ],
                        'en' => [
                            '**Caddy: a domain\'s TLS dropped after the repair hook (14-Sep incident).** The repair DELETEd all TLS policies and rebuilt from scratch every run; with transiently incomplete CF inputs a host was left without an applicable policy and the handshake returned "no peer certificate" even though the route existed. `patchTlsPolicies()` is now idempotent (no change → no write) and uses an atomic replace (no DELETE window). The repair also verifies end-to-end, via a local SNI handshake, that every host serving a certificate BEFORE still serves one AFTER; if not, it reverts to the prior snapshot and alerts',
                            '**WordPress returned intermittent 502:** the PHP-FPM worker segfaulted instantly due to OPcache JIT (`opcache.jit`), which has known crashes with WordPress and adds nothing for web loads. `bin/update.sh` now disables JIT on all PHP-FPM (`99-musedock-opcache.ini` drop-in) and restarts FPM; regular OPcache stays on',
                            '**Mail certificate renewal:** the mail server reuses the `*.musedock.com` wildcard that Caddy auto-renews. A path mismatch could leave Postfix/Dovecot pointing at a stale cert after a renewal. `ensureMailCertViaCaddy()` now always writes the stable pair `/etc/mail-certs/mail.crt` + `mail.key` as canonical (plus per-hostname copies for compatibility), and the sync cron (`17 */6 * * *`) refreshes both and reloads Postfix+Dovecot on every renewal',
                        ],
                    ],
                    'added' => [
                        'es' => [
                            '**Reparador de Caddy solo en arranque + log de constancia:** se quito `ExecReload` del drop-in (queda solo `ExecStartPost`), para que el panel no tenga la ultima palabra sobre la config de Caddy tras cada recarga de terceros. Cada ejecucion se registra en `LogService` (`caddy.repair`) con hosts antes/despues y certs verificados',
                            '**`cli/repair-mail-cert-sync.php`**: repara la propagacion del cert en nodos de correo con Caddy (apunta Postfix y reescribe `10-ssl.conf` de Dovecot a la ruta estable, y recarga). Se salta los nodos sin Caddy (gestionados por certbot). Se ejecuta automaticamente tras cada actualizacion del panel via `bin/update.sh`, corrigiendo los nodos que venian de versiones antiguas',
                        ],
                        'en' => [
                            '**Caddy repair runs only at startup + audit log:** `ExecReload` was removed from the drop-in (only `ExecStartPost` remains), so the panel no longer has the last word over Caddy config after every third-party reload. Each run is logged to `LogService` (`caddy.repair`) with hosts before/after and certs verified',
                            '**`cli/repair-mail-cert-sync.php`**: repairs cert propagation on Caddy-based mail nodes (points Postfix and rewrites Dovecot `10-ssl.conf` to the stable path, then reloads). Skips non-Caddy nodes (certbot-managed). Runs automatically after each panel update via `bin/update.sh`, fixing nodes upgraded from older releases',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.221',
                'date' => '2026-09-11',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'El certificado de Caddy vuelve a llegar a Postfix y Dovecot en nodos actualizados desde versiones antiguas (ruta estable mail.crt/mail.key, reparación al actualizar).',
                    ],
                ],
            ],
            [
                'version' => '1.0.220',
                'date' => '2026-08-18',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'Documentada en el changelog la versión 1.0.219 (sin cambios de código).',
                    ],
                ],
            ],
            [
                'version' => '1.0.219',
                'date' => '2026-08-18',
                'badge' => 'success',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '**Caddy: el reparador podia dejar sin servicio la web (incidente critico).** En servidores donde el panel comparte Caddy con otras webs, el hook de reparacion (`repair-caddy-routes.php`, que systemd ejecuta tras cada arranque/recarga) podia dejar la config activa reducida a un unico host (el del panel), tirando el resto de sitios y sus certificados TLS de forma invisible. Causa: un TOCTOU en `ensureCaddyHttpServerReady()` — al parchear el `listen` de `srv0`, la lectura inmediata de las rutas podia devolver `null` de forma transitoria; el codigo lo interpretaba como "servidor vacio" y hacia `PUT []`, borrando todas las rutas reales. Corregido con: (1) **relectura con reintentos** antes de actuar, (2) **testigo** del numero de rutas previo al parcheo y (3) **nunca vaciar `srv0`** (server compartido) por una lectura perdida — solo se inicializa cuando se confirma genuinamente vacio',
                        ],
                        'en' => [
                            '**Caddy: the repair hook could take the website down (critical incident).** On servers where the panel shares Caddy with other sites, the repair hook (`repair-caddy-routes.php`, run by systemd after every start/reload) could reduce the active config to a single host (the panel), silently dropping every other site and its TLS certificate. Cause: a TOCTOU in `ensureCaddyHttpServerReady()` — after patching `srv0`\'s `listen`, the immediate read of routes could transiently return `null`; the code read that as "empty server" and issued `PUT []`, wiping all real routes. Fixed with: (1) **re-read with retries** before acting, (2) a **witness** of the route count taken before the patch, and (3) **never empty `srv0`** (a shared server) on a lost read — it is only initialized when confirmed genuinely empty',
                        ],
                    ],
                    'added' => [
                        'es' => [
                            '**Red de seguridad del reparador de Caddy:** `repair-caddy-routes.php` fotografia la config completa y el conjunto de hosts servidos ANTES de tocar nada; al terminar, si desaparecio cualquier host, **revierte** a la instantanea previa (`POST /load`, sin re-disparar el hook) y **avisa** por email/notificacion (registro `caddy.repair`). El nucleo del incidente fue que nadie se entero durante 9 dias: ahora cualquier reduccion de hosts se detecta, se revierte y se notifica',
                        ],
                        'en' => [
                            '**Caddy repair safety net:** `repair-caddy-routes.php` snapshots the full config and the set of served hosts BEFORE touching anything; on completion, if any host disappeared it **reverts** to the prior snapshot (`POST /load`, without re-firing the hook) and **alerts** by email/notification (`caddy.repair` log). The core of the incident was that nobody noticed for 9 days: any host reduction is now detected, reverted and reported',
                        ],
                    ],
                    'notes' => [
                        'es' => [
                            'Tras actualizar, `bin/update.sh` reinstala el hook de reparacion ya corregido. En servidores que aplicaron la mitigacion interina (borrar el drop-in `zz-musedock-panel-repair.conf`), la actualizacion lo repone con la version segura',
                        ],
                        'en' => [
                            'After updating, `bin/update.sh` reinstalls the (now fixed) repair hook. On servers that applied the interim mitigation (removing the `zz-musedock-panel-repair.conf` drop-in), the update restores it with the safe version',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.218',
                'date' => '2026-07-29',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'La compilación de los módulos DNS de Caddy en un nodo se hace en segundo plano y el master consulta su avance (tarda minutos y antes cortaba la petición).',
                    ],
                ],
            ],
            [
                'version' => '1.0.217',
                'date' => '2026-07-29',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'La copia de un hosting de varios GB ya no se da por muerta a los 3 minutos (se informa del avance cada 10 s) y se corta si deja de pasar datos.',
                    ],
                ],
            ],
            [
                'version' => '1.0.216',
                'date' => '2026-07-29',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Suspender un hosting en un nodo fallaba siempre (faltaban datos del pool PHP).',
                    ],
                    'changed' => [
                        'Fechas en formato español con «hace X días».',
                    ],
                ],
            ],
            [
                'version' => '1.0.215',
                'date' => '2026-07-29',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'La sincronización completa envía también los alias y redirecciones de cada hosting y las redirecciones sueltas.',
                    ],
                ],
            ],
            [
                'version' => '1.0.214',
                'date' => '2026-07-29',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Las redirecciones de dominio sin hosting no llegaban nunca a los nodos; ahora se envían al crearlas, borrarlas y al sincronizar todo.',
                        'Una sincronización completa cancela los fallos viejos de la cola de ese nodo, y el aviso de desincronización del Dashboard desaparece al terminar.',
                    ],
                    'added' => [
                        'Configurar como master un cluster de PostgreSQL concreto, de forma segura, desde Replicación.',
                    ],
                ],
            ],
            [
                'version' => '1.0.213',
                'date' => '2026-07-24',
                'badge' => 'info',
                'changes' => [
                    'security' => [
                        'Bloqueado el método antiguo de activar la réplica de PostgreSQL: tocaba el cluster del panel, lo abría a todas las interfaces y lo reiniciaba (tumbaba el panel).',
                    ],
                ],
            ],
            [
                'version' => '1.0.212',
                'date' => '2026-07-24',
                'badge' => 'info',
                'changes' => [
                    'security' => [
                        'Promover y degradar (acciones que reconstruyen bases de datos) solo se aceptan de un nodo registrado y hacia la IP de un nodo registrado.',
                        'Comprobación de testigo (¿llega este nodo a esa IP?) solo hacia nodos registrados y puertos permitidos, para que un token filtrado no sirva para escanear puertos.',
                    ],
                ],
            ],
            [
                'version' => '1.0.211',
                'date' => '2026-07-23',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'La CA interna del cluster quedaba ilegible para el panel (creada por root) y la verificación TLS a ese nodo fallaba; ahora se corrige el propietario.',
                    ],
                ],
            ],
            [
                'version' => '1.0.210',
                'date' => '2026-07-23',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Al sincronizar, varios alias del mismo dominio se tomaban como duplicados y solo se enviaba el primero.',
                    ],
                ],
            ],
            [
                'version' => '1.0.209',
                'date' => '2026-07-23',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Botones «Sincronizar ahora» para reenviar dominios, buzones y alias a un nodo (sin borrar nada) y «Sincronizar contactos ahora».',
                    ],
                ],
            ],
            [
                'version' => '1.0.208',
                'date' => '2026-07-23',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'El inicio de sesión de CardDAV/CalDAV contra Dovecot se recuerda 30 s (solo los aciertos, con hash): un cliente hace muchas peticiones seguidas y cada una tardaba.',
                    ],
                    'fixed' => [
                        'Validación contra el Dovecot local por SSL 993 y, si no, 143 sin TLS (solo dentro de la máquina).',
                    ],
                ],
            ],
            [
                'version' => '1.0.207',
                'date' => '2026-07-22',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'El master muestra el progreso de la instalación de CardDAV en un nodo.',
                    ],
                ],
            ],
            [
                'version' => '1.0.206',
                'date' => '2026-07-22',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Las peticiones DAV llegan bien a Baïkal («Requested uri is out of base uri»): ruta estándar de PHP, y la raíz y .well-known redirigen a /dav.php/.',
                        'Baïkal puede escribir su configuración.',
                    ],
                ],
            ],
            [
                'version' => '1.0.205',
                'date' => '2026-07-22',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Formularios de la pantalla de correo que no enviaban el token CSRF y fallaban.',
                    ],
                ],
            ],
            [
                'version' => '1.0.204',
                'date' => '2026-07-22',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'La instalación de CardDAV muestra su avance (porcentaje y fase).',
                    ],
                    'fixed' => [
                        'Mensaje claro si no se puede crear la carpeta de instalación.',
                    ],
                ],
            ],
            [
                'version' => '1.0.203',
                'date' => '2026-07-22',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Servicio de contactos y calendarios (Baïkal) con acceso por la cuenta de correo, publicado en Caddy y con réplica al nodo de relevo (el master le envía una copia completa).',
                        'Guía «Contactos y calendarios».',
                    ],
                    'security' => [
                        'Las copias de contactos y los ficheros recibidos no se vuelcan enteros en el registro del cluster.',
                    ],
                ],
            ],
            [
                'version' => '1.0.202',
                'date' => '2026-07-22',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Los alias (y sus borrados) se replican a todos los nodos de correo.',
                    ],
                ],
            ],
            [
                'version' => '1.0.201',
                'date' => '2026-07-22',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Las protecciones anti-abuso del correo (fail2ban, límite de envío, lista blanca) se aplican también en los nodos de correo, para que un nodo promovido tenga las mismas.',
                        'Guías de puertos del correo y de seguridad del correo.',
                    ],
                    'changed' => [
                        'Al promoverse, el nodo pasa a ser la fuente del correo y envía sus dominios y buzones a los demás.',
                    ],
                    'security' => [
                        'El hash de la contraseña de un buzón ya no queda en el registro replicado del panel.',
                    ],
                ],
            ],
            [
                'version' => '1.0.200',
                'date' => '2026-07-21',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'Roundcube guarda sus datos (identidades, contactos, preferencias) en PostgreSQL, en una base que se replica, y no en SQLite local.',
                    ],
                    'fixed' => [
                        'La ruta del webmail se pone la primera en Caddy, para que no la capture la ruta comodín del panel («dominio no configurado»).',
                    ],
                ],
            ],
            [
                'version' => '1.0.199',
                'date' => '2026-07-21',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Un solo alias recoge-todo por dominio (al marcar uno se desmarca el anterior).',
                        'Guardar un alias desactivado fallaba en PostgreSQL (el valor falso llegaba vacío).',
                        'El webmail no se publicaba porque no encontraba el socket de PHP-FPM (es un socket, no un fichero).',
                    ],
                    'changed' => [
                        'Al crear un buzón se elige sola la web del mismo dominio; mejoras en la ficha del dominio de correo.',
                    ],
                ],
            ],
            [
                'version' => '1.0.198',
                'date' => '2026-07-21',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Se abre el puerto de la base del panel (5433) en el cortafuegos del master solo para la IP de la VPN del nodo: el instalador de la réplica se quedaba colgado en «verificar PostgreSQL». Nunca se abre a Internet.',
                    ],
                ],
            ],
            [
                'version' => '1.0.197',
                'date' => '2026-07-21',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'El estado de la réplica de correo de cada nodo viaja en su latido (heartbeat): la página de Infraestructura ya no espera a nodos lentos.',
                    ],
                    'fixed' => [
                        'La instalación comprueba que el nodo no solo recibió la orden sino que la ejecutó bien antes de lanzar el paso final.',
                    ],
                ],
            ],
            [
                'version' => '1.0.196',
                'date' => '2026-07-21',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'La tabla de Infraestructura de correo muestra si cada nodo ya tiene la réplica (ninguna, instalando, solo servicios, lista) y el botón dice «Reinstalar» cuando ya existe.',
                    ],
                ],
            ],
            [
                'version' => '1.0.195',
                'date' => '2026-07-21',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'La instalación de la réplica de correo en un nodo muestra su progreso en una ventana (se consulta al nodo mientras instala).',
                    ],
                    'fixed' => [
                        'El paso final de la réplica de correo se reintenta durante toda la instalación de Dovecot (puede tardar minutos) en vez de rendirse a los 3 intentos.',
                    ],
                ],
            ],
            [
                'version' => '1.0.194',
                'date' => '2026-07-21',
                'badge' => 'info',
                'changes' => [
                    'fixed' => [
                        'Al reincorporar un nodo como copia, cada cluster de PostgreSQL se reconfigura como réplica del nuevo master con pg_rewind (solo lo que cambió) y, si no se puede, con una copia completa; sustituye al método antiguo de un solo cluster, que fallaba.',
                    ],
                    'added' => [
                        'Guía «Correo en alta disponibilidad» (mail-ha).',
                    ],
                ],
            ],
            [
                'version' => '1.0.193',
                'date' => '2026-07-21',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            '**Reingreso incremental del master (pg_rewind):** cuando un master caido vuelve, se reincorpora como slave absorbiendo solo lo que cambio durante la caida, sin recopiar el cluster entero. Con guards (verifica que el origen es PRIMARY, prerrequisito `wal_log_hints` leido incluso con el cluster parado), copia previa con `--reflink=auto` y rollback en cada fallo',
                            '**Banda de UID dedicada para hostings** (desde 20000): los usuarios de sistema de los hostings se asignan fuera del rango del SO, de modo que el mismo UID queda libre en todos los nodos y la sincronizacion lo reproduce identico. GID = UID en todos los nodos',
                            '**Correo en modo replica de respaldo (failover):** desde el panel del master (Mail → Infra) se instala el correo en un nodo slave como copia viva. El master orquesta todo por el canal seguro del cluster (abre pg_hba, comparte el secreto dsync, configura ambos lados) y el slave lee las cuentas del master por WireGuard; los mensajes se replican por dsync. Si el master cae, el slave sirve el correo con los buzones ya copiados',
                        ],
                        'en' => [
                            '**Incremental master rejoin (pg_rewind):** when a downed master returns, it rejoins as a slave absorbing only what changed while it was down, instead of recopying the whole cluster. With guards (source must be PRIMARY, `wal_log_hints` prerequisite read even when the cluster is stopped), a prior backup via `--reflink=auto`, and rollback on every failure',
                            '**Dedicated hosting UID band** (from 20000): hosting system users are allocated outside the OS range, so the same UID stays free on every node and sync reproduces it identically. GID = UID across nodes',
                            '**Mail backup-replica (failover):** from the master panel (Mail → Infra) you install mail on a slave node as a live copy. The master orchestrates everything over the secure cluster channel (opens pg_hba, shares the dsync secret, configures both ends) and the slave reads accounts from the master over WireGuard; messages replicate via dsync. If the master goes down, the slave serves mail with the mailboxes already copied',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            '**Deriva silenciosa de UID entre nodos:** al sincronizar un hosting, si el UID del master estaba ocupado en el slave, se asignaba otro sin avisar. Ahora el conflicto se registra y el usuario se mantiene dentro de la banda dedicada',
                            '**Fuga de credenciales en el log replicado:** la accion de cluster registraba el payload completo (con contrasenas en claro) en `panel_log`, que se replica a todos los nodos. Ahora los campos sensibles se redactan antes de loguear',
                            '**dsync:** el drop-in de Dovecot no incluia el fichero de secreto (la autenticacion nunca se aplicaba) y cada lado generaba un secreto distinto; ademas faltaba la sincronizacion inicial de los buzones existentes. Corregido: secreto compartido a ambos lados, `!include` del fichero, y sync inicial encolado que se reintenta hasta que Dovecot esta listo',
                        ],
                        'en' => [
                            '**Silent UID drift between nodes:** when syncing a hosting, if the master UID was taken on the slave, another was assigned without warning. The conflict is now logged and the user is kept inside the dedicated band',
                            '**Credential leak in the replicated log:** the cluster action logged the full payload (with cleartext passwords) into `panel_log`, which replicates to every node. Sensitive fields are now redacted before logging',
                            '**dsync:** the Dovecot drop-in did not include the secret file (auth never applied) and each side generated a different secret; the initial sync of existing mailboxes was also missing. Fixed: shared secret on both ends, `!include` of the file, and an enqueued initial sync retried until Dovecot is ready',
                        ],
                    ],
                    'notes' => [
                        'es' => [
                            '`wal_log_hints=on` + `listen_addresses` en la WireGuard aplicados al cluster panel (5433) en produccion, habilitando pg_rewind. El panel replica la configuracion entre nodos de forma logica (por API/cola), no por replicacion fisica de PostgreSQL',
                        ],
                        'en' => [
                            '`wal_log_hints=on` + `listen_addresses` on WireGuard applied to the panel cluster (5433) in production, enabling pg_rewind. The panel replicates config between nodes logically (via API/queue), not via physical PostgreSQL replication',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.192',
                'date' => '2026-07-18',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            '**Modulo anti-abuso de envio de correo** (Mail → Anti-spam): controles combinables para que un buzon comprometido no pueda enviar spam masivo. Todos se activan por separado',
                            '**Modo de envio por buzon** (con valor por defecto por dominio): `normal` (clientes + webmail), `solo webmail` (rechaza SMTP externo, bloquea una contrasena robada usada por un bot) o `solo lectura` (no envia). Se aplica en vivo via `smtpd_sender_login_maps` + `reject_authenticated_sender_login_mismatch`, sin recarga; el webmail sigue enviando (inyeccion local)',
                            '**Limite de tasa** por buzon (X correos/hora) via el modulo ratelimit de Rspamd; **lista blanca de dominios** (interruptor maestro); **fail2ban** para fuerza bruta SMTP/IMAP (filtros postfix-sasl y dovecot)',
                            'Selector de politica en el editor de cada buzon y valores por defecto por dominio (los buzones nuevos los heredan)',
                        ],
                        'en' => [
                            '**Mail send anti-abuse module** (Mail → Anti-spam): combinable controls so a compromised mailbox cannot blast spam. Each layer toggles independently',
                            '**Per-mailbox send mode** (with a per-domain default): `normal` (clients + webmail), `webmail only` (refuses external SMTP, blocks a stolen password used by a bot) or `read only` (cannot send). Applied live via `smtpd_sender_login_maps` + `reject_authenticated_sender_login_mismatch`, no reload; webmail still sends (local injection)',
                            '**Per-mailbox rate limit** (X mails/hour) via the Rspamd ratelimit module; **domain send whitelist** (master switch); **fail2ban** for SMTP/IMAP brute force (postfix-sasl and dovecot filters)',
                            'Policy selector in the mailbox editor and per-domain defaults (new mailboxes inherit them)',
                        ],
                    ],
                    'notes' => [
                        'es' => [
                            'Todos los interruptores nacen DESACTIVADOS: nada cambia en el correo hasta que el operador los activa. La config de Postfix/Rspamd/fail2ban se genera de forma idempotente y se recarga solo el servicio afectado',
                        ],
                        'en' => [
                            'All switches default OFF: nothing changes until the operator enables them. Postfix/Rspamd/fail2ban config is generated idempotently and only the affected service is reloaded',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.191',
                'date' => '2026-07-18',
                'badge' => 'success',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '**Rol de BBDD del correo:** la instalacion fallaba con `permission denied to create role` porque el panel creaba el usuario `musedock_mail` con su propio usuario de BBDD (sin CREATEROLE). Ahora el rol se crea como superusuario `postgres`, idempotente',
                            '**Certificado vs Caddy (puerto 80):** el instalador usaba `certbot --standalone`, que exige el puerto 80, pero Caddy ya lo tiene en un master, asi que fallaba y caia a un cert auto-firmado (los clientes avisaban). Ahora, si Caddy esta activo, **Caddy emite el certificado** (reutilizando su politica TLS y con renovacion automatica); certbot queda solo para un nodo de correo sin Caddy',
                            '**Certificado comodin:** Caddy suele emitir `*.dominio.com` por DNS-01, asi que no existe `mail.dominio.com.crt`. El instalador lo buscaba por nombre y no lo encontraba. Ahora se localiza por **SAN** (host o comodin) y un cron lo re-sincroniza tras cada renovacion',
                            '**Espera de emision:** el DNS-01 espera la propagacion del TXT en Cloudflare (>90s habitualmente); el instalador se rendia antes. Ampliada la espera a 150s',
                            '**Puertos 587/465:** `submission` se anadia como texto crudo a master.cf y a veces no escuchaba. Ahora `submission` (587) y `smtps` (465) se configuran con `postconf -M/-P` y arrancan de forma fiable',
                            '**No saltar el auto-firmado:** al reinstalar, el paso SSL se saltaba si existia cualquier cert, dejando el auto-firmado sin actualizar. Ahora lo detecta y reintenta el real',
                        ],
                        'en' => [
                            '**Mail DB role:** install failed with `permission denied to create role` because the panel created `musedock_mail` with its own DB user (no CREATEROLE). The role is now created as the `postgres` superuser, idempotently',
                            '**Certificate vs Caddy (port 80):** the installer used `certbot --standalone`, which needs port 80, but Caddy already owns it on a master, so it failed and fell back to a self-signed cert (clients warned). Now, if Caddy is running, **Caddy issues the certificate** (reusing its TLS policy, auto-renewed); certbot is kept only for a dedicated mail node without Caddy',
                            '**Wildcard certificate:** Caddy usually issues `*.domain.com` via DNS-01, so there is no `mail.domain.com.crt`. The installer looked it up by filename and missed it. It is now matched by **SAN** (host or wildcard) and a cron re-syncs it after each renewal',
                            '**Issuance wait:** DNS-01 waits for the Cloudflare TXT to propagate (routinely >90s); the installer gave up too early. Wait raised to 150s',
                            '**Ports 587/465:** submission was appended as raw text to master.cf and sometimes did not listen. submission (587) and smtps (465) are now set via `postconf -M/-P` and come up reliably',
                            '**Do not skip self-signed:** on reinstall the SSL step skipped if any cert existed, leaving a self-signed one in place. It now detects self-signed and re-issues',
                        ],
                    ],
                    'added' => [
                        'es' => [
                            '**Monitor de certificados en bucle de fallo:** un dominio muerto reintentando su cert sin parar agota el cupo de Let\'s Encrypt (5 fallos/hora) y puede bloquear los certificados de todos los demas dominios y del correo (le paso a gregorioevans.com: 1.375 fallos/hora bloqueando mail.musedock.com). Ahora el worker revisa cada ~30 min los fallos ACME de Caddy y **avisa al admin por email** cuando un dominio supera 20 fallos. Anti-spam: re-avisa como mucho cada 12h. Solo informa; nunca da de baja un dominio solo',
                            '**Badge de estado del certificado** en Mail → Servidor de Mail Local: verde (valido), ambar (auto-firmado o caduca en ≤10 dias), rojo (caducado o inexistente), con emisor y caducidad en el tooltip',
                        ],
                        'en' => [
                            '**Certificate failure-loop monitor:** a dead domain retrying its cert forever exhausts Let\'s Encrypt\'s 5-failures/hour budget and can block certs for every other domain and for mail (gregorioevans.com did: 1375 failures/hour blocking mail.musedock.com). The worker now scans Caddy ACME failures every ~30 min and **emails the admin** when a domain crosses 20 failures. Anti-spam: re-alerts at most every 12h. Reports only; never disables a domain itself',
                            '**Certificate status badge** in Mail → Local mail server: green (valid), amber (self-signed or expiring in ≤10 days), red (expired or missing), with issuer and expiry in the tooltip',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.190',
                'date' => '2026-07-17',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'Réplica real de los buzones de correo entre dos nodos (Dovecot dsync por la VPN), para que el correo sobreviva a un relevo; tarjeta en Cluster con estado y activación con prueba previa.',
                        'Ayuda en llano de la «Sincronización completa» y guía de cómo funciona de verdad la copia de ficheros.',
                    ],
                    'fixed' => [
                        'La sincronización completa sigue aunque se reinicie el panel (proceso separado) y se detecta una sincronización «zombi» cuyo proceso murió, en vez de dejar la ventana esperando para siempre.',
                    ],
                ],
            ],
            [
                'version' => '1.0.189',
                'date' => '2026-07-17',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            '**Replicación real de correo (Dovecot dsync) — alta disponibilidad.** Antes un slave recibía la *configuración* de correo (cuentas, contraseñas, cuotas, dominios, DKIM), porque vive en la BBDD replicada, pero **NO los mensajes**: `lsyncd` solo copia `/var/www/vhosts`, no `/var/mail/vhosts`. En un failover del nodo de correo el usuario podia autenticarse pero ver el **buzon vacio**. Nuevo `MailReplicationService` que configura la replicacion nativa de Dovecot (`replicator` + `dsync`) entre dos nodos sobre WireGuard',
                            'Se usa **dsync a proposito, nunca rsync**: rsync sobre un Maildir vivo corrompe buzones con entregas concurrentes; dsync entiende la semantica de Maildir/IMAP (UIDs, flags, expunges) y fusiona en ambos sentidos con seguridad',
                            '`setupPair` orquesta ambos extremos desde el master (cada nodo apunta al otro), comparte un secreto doveadm y lanza la sincronizacion inicial. Con backup del `.conf` y **rollback automatico** si Dovecot no arranca — el correo nunca se queda caido por un error de replicacion',
                            '**Failover de correo:** al promover un nodo a master, los dominios que apuntaban al nodo caido se **reasignan automaticamente al superviviente**, para que el correo nuevo se entregue localmente y los buzones (ya replicados) esten presentes',
                        ],
                        'en' => [
                            '**Real mail replication (Dovecot dsync) — high availability.** Until now a slave received the mail *configuration* (accounts, passwords, quotas, domains, DKIM), because it lives in the replicated DB, but **NOT the messages**: lsyncd only copies /var/www/vhosts, not /var/mail/vhosts. On a mail-node failover a user could authenticate but see an **empty mailbox**. New MailReplicationService configures Dovecot native replication (replicator + dsync) between two nodes over WireGuard',
                            'dsync is used **deliberately, never rsync**: rsync over a live Maildir corrupts mailboxes under concurrent delivery; dsync understands Maildir/IMAP semantics (UIDs, flags, expunges) and merges both directions safely',
                            'setupPair orchestrates both ends from the master (each node points at the other), shares a doveadm secret and runs the initial sync. It backs up the .conf and **rolls back automatically** if Dovecot fails to start — mail is never left down by a replication error',
                            '**Mail failover:** promoting a node to master **reassigns** mail domains that pointed at the dead node to the survivor, so new mail is delivered locally and the (already replicated) mailboxes are present',
                        ],
                    ],
                    'notes' => [
                        'es' => [
                            'Pensado para el escenario de **dos servidores** (p. ej. mortadelo y Filemon): activa el correo en el principal y replica con el secundario para tener respaldo real de los mensajes',
                            'Los nodos deben tener Dovecot instalado antes de activar la replicacion de correo',
                        ],
                        'en' => [
                            'Designed for the **two-server** scenario (e.g. mortadelo and Filemon): enable mail on the primary and replicate with the secondary for a real backup of the messages',
                            'Nodes must have Dovecot installed before enabling mail replication',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.188',
                'date' => '2026-07-17',
                'badge' => 'danger',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '**CRITICO — Caida total de Caddy:** guardar el token de Cloudflare reinicia Caddy, y ese reinicio activo una mina latente: `install.sh` generaba el override de systemd con `ExecStartPost` **sin el prefijo `-`**. Cuando `repair-caddy-routes.php` salia con codigo distinto de 0 (la API admin de Caddy aun no estaba lista), **systemd mataba Caddy con SIGKILL**: todos los dominios caidos y bucle de reinicio. El token era correcto; el fallo era del panel',
                            'El instalador genera ahora el override con `-` en todos los hooks: un script de reparacion que falle **no puede volver a tumbar Caddy**',
                            '`repair-caddy-routes.php` espera hasta 30s a que la API admin responda (antes se rendia al primer intento) y sale con **codigo 0** cuando no puede reparar: una BBDD caida o una API no lista **ya no pueden tirar el servidor web**',
                            '**El token de Cloudflare nunca llegaba a los slaves (cifrado imposible de abrir):** los tokens se cifran con `sha256(DB_PASS)` y **cada nodo tiene su propio `DB_PASS`**, asi que un slave **nunca** podia descifrar un token cifrado por el master. Ahora el master **descifra con su clave** y envia el token por el canal **TLS mutuo** del cluster; el slave lo **re-cifra con su propia clave** al guardarlo, sin quedar en claro en reposo',
                            '**El token nunca llegaba (helper inexistente):** `/usr/local/bin/update-caddy-token.sh` estaba puesto **a mano** en el master y **el instalador nunca lo creaba**, por lo que **ningun nodo recien instalado podia aplicar el token**: el `file_exists()` del handler se saltaba sin log ni aviso. El instalador lo genera ahora (escritura atomica, backup con fecha de `/etc/default/caddy`, reinicio verificando que Caddy vuelve) junto con su regla de sudoers',
                            '**Exito falso:** el panel decia «Token propagado a Caddy (master y slaves)» **sin comprobar los slaves**. Ahora cada nodo informa del motivo concreto del fallo y la interfaz indica **que nodo fallo y por que**; solo confirma exito global cuando el token se aplico de verdad en todos',
                            '**La web se quedaba parada unos 10s en cada recarga de Caddy:** el `ExecReload` encadenaba `sleep 5` mas el script de reparacion. Ahora la reparacion corre **desacoplada** (`systemd-run --no-block`) y `systemctl reload caddy` vuelve al instante',
                            '**`ERR_CONNECTION_CLOSED` al propagar el token:** el reinicio de Caddy mata la conexion del propio panel. El formulario envia ahora los datos fuera de banda, muestra un aviso de espera, **sondea hasta que el panel responde** y recarga solo entonces',
                        ],
                        'en' => [
                            '**CRITICAL — Full Caddy outage:** saving the Cloudflare token restarts Caddy, and that restart tripped a latent mine: `install.sh` generated the systemd override with `ExecStartPost` **without the `-` prefix**. When `repair-caddy-routes.php` exited non-zero (Caddy admin API not up yet), **systemd SIGKILLed Caddy**: every domain down and a restart loop. The token was fine; the bug was the panel',
                            'The installer now generates the override with `-` on every hook: a failing repair script **can never take Caddy down again**',
                            '`repair-caddy-routes.php` waits up to 30s for the admin API (it used to give up on the first probe) and exits with **code 0** when it cannot repair: a downed database or an API that is not ready **can no longer take the web server down**',
                            '**Cloudflare token never reached the slaves (undecryptable by design):** tokens are encrypted with `sha256(DB_PASS)` and **every node has its own `DB_PASS`**, so a slave could **never** decrypt a token encrypted by the master. The master now **decrypts with its own key** and sends the token over the cluster mutual-TLS channel; the slave **re-encrypts it with its own key** when storing, so it never lands in cleartext at rest',
                            '**Token never reached the slaves (missing helper):** `/usr/local/bin/update-caddy-token.sh` had been placed **by hand** on the master and **the installer never created it**, so **no freshly installed node could apply the token**: the handler `file_exists()` check just skipped, with no log or warning. The installer now ships it (atomic write, timestamped backup of `/etc/default/caddy`, restart with verification that Caddy came back) plus its sudoers rule',
                            '**False success:** the panel claimed "Token propagated to Caddy (master and slaves)" **without checking the slaves**. Each node now reports the concrete failure reason and the UI shows **which node failed and why**; global success is only confirmed when the token really applied everywhere',
                            '**The web stalled for ~10s on every Caddy reload:** `ExecReload` chained `sleep 5` plus the repair script. The repair now runs **detached** (`systemd-run --no-block`) and `systemctl reload caddy` returns immediately',
                            '**`ERR_CONNECTION_CLOSED` when propagating the token:** restarting Caddy kills the panel own connection. The form now submits out-of-band, shows a waiting overlay, **polls until the panel answers** and only then reloads',
                        ],
                    ],
                    'added' => [
                        'es' => [
                            '**Paridad del binario de Caddy entre master y slaves.** Los modulos DNS (`dns.providers.cloudflare`, `route53`...) van **compilados dentro del binario**: no se pueden anadir por la API de Caddy y no viajan ni por la base de datos replicada ni por lsyncd. Un slave instalado desde apt entra en el cluster con aspecto sano pero **no puede emitir certificados DNS-01 en un failover**',
                            'Nueva tarjeta en `Settings → Cluster → Nodos`: semaforo por nodo (igualado / difiere / faltan modulos) y boton **«Igualar modulos»** que hace **dry-run primero**, muestra el plan, pide confirmacion y solo entonces compila los modulos que faltan via `xcaddy`',
                            'Nuevo `CaddyBinaryService`: version, hash SHA-256 y modulos DNS de cada nodo, con comparacion contra el master y severidad **critica** cuando faltan modulos que el master si tiene',
                            '`install.sh` avisa tras instalar el Caddy estandar de apt de que **no trae modulos DNS compilados**, indicando donde instalarlos',
                        ],
                        'en' => [
                            '**Caddy binary parity between master and slaves.** DNS modules (`dns.providers.cloudflare`, `route53`...) are **compiled into the binary**: they cannot be added through Caddy API and travel neither via the replicated database nor lsyncd. A slave installed from apt joins the cluster looking healthy but **cannot issue DNS-01 certificates on failover**',
                            'New card in `Settings → Cluster → Nodos`: per-node status (matched / differs / missing modules) and an **"Igualar modulos"** button that **dry-runs first**, shows the plan, asks for confirmation and only then builds the missing modules via `xcaddy`',
                            'New `CaddyBinaryService`: version, SHA-256 hash and DNS modules per node, compared against the master, with **critical** severity when a node misses modules the master has',
                            '`install.sh` warns after installing the stock apt Caddy that it **ships no compiled DNS modules**, pointing at where to install them',
                        ],
                    ],
                    'notes' => [
                        'es' => [
                            '`Failover → Cuentas Cloudflare`: **«Propagar token a Caddy» es una accion puntual, no un ajuste** — reinicia Caddy en el master y en todos los slaves, por eso no se queda marcada. En su lugar se muestra la **fecha de la ultima propagacion**',
                            'Los nodos instalados **antes** de esta version no tienen `update-caddy-token.sh`: hay que copiarlo una vez o reinstalar el panel en ellos. A partir de esta version, **todo nodo nuevo nace con el**',
                        ],
                        'en' => [
                            '`Failover → Cloudflare accounts`: **"Propagate token to Caddy" is a one-shot action, not a setting** — it restarts Caddy on the master and every slave, which is why it does not stay checked. The **last propagation timestamp** is shown instead',
                            'Nodes installed **before** this version lack `update-caddy-token.sh`: copy it once or reinstall the panel there. From this version on, **every new node ships with it**',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.187',
                'date' => '2026-07-14',
                'badge' => 'info',
                'changes' => [
                    'changed' => [
                        'Documentada en el changelog la reescritura de la replicación multi-cluster de 1.0.186 (sin cambios de código).',
                    ],
                ],
            ],
            [
                'version' => '1.0.186',
                'date' => '2026-07-14',
                'badge' => 'danger',
                'changes' => [
                    'added' => [
                        'es' => [
                            '`PgClusterService`: identidad explicita de cada cluster PostgreSQL desde `pg_lsclusters` (version, cluster, puerto, data_dir, config, hba, unit systemd). Un cluster inexistente devuelve `NULL` en vez de un fallback peligroso',
                            '`setupPgSlaveForCluster()`: procedimiento slave **seguro** — actua sobre **un solo cluster** (`pg_ctlcluster`), transmite a un directorio **temporal**, valida `PG_VERSION` y `standby.signal`, **aparta** el directorio anterior (`mv`, nunca borra) y hace **rollback automatico** si el arranque falla. Verifica que la version mayor de master y slave coincide',
                            'Tabla `replication_pg_instances`: un slave puede replicar **varios clusters** a la vez (14/main, 14/panel, 16/musemind) con slot fisico y `application_name` unicos por slave+cluster',
                            '**Preflight + dry-run**: informe previo con cluster, puerto, directorio, tamano de datos, espacio libre, conectividad WireGuard, compatibilidad de version, comandos exactos, ficheros y servicios afectados, riesgos y tiempo estimado',
                            '**Confirmacion literal** que incluye slave, cluster y puerto (`SLAVE:filemon CLUSTER:14/main PORT:5432`), para que un texto copiado no pueda apuntar a la instancia equivocada',
                            '**Matriz de replicacion** en la UI: `Slave | Motor | Instancia | Puerto | Rol | Estado | Lag | Slot | Ultimo error`, con refresco automatico',
                            'Suite de tests (`tests/replication_test.php`): 38 comprobaciones sobre 12 escenarios, todas de solo lectura',
                        ],
                        'en' => [
                            '`PgClusterService`: explicit identity for each PostgreSQL cluster from `pg_lsclusters` (version, cluster, port, data_dir, config, hba, systemd unit). A nonexistent cluster returns `NULL` instead of a dangerous fallback',
                            '`setupPgSlaveForCluster()`: **safe** slave procedure — acts on **one cluster only** (`pg_ctlcluster`), streams into a **temp** directory, validates `PG_VERSION` and `standby.signal`, **moves the old directory aside** (`mv`, never deletes) and **rolls back automatically** if startup fails. Verifies master/slave major versions match',
                            '`replication_pg_instances` table: one slave can replicate **several clusters** at once (14/main, 14/panel, 16/musemind) with a unique physical slot and `application_name` per slave+cluster',
                            '**Preflight + dry-run**: pre-flight report with cluster, port, data dir, data size, free space, WireGuard reachability, version compatibility, exact commands, files and services affected, risks and estimated time',
                            '**Literal confirmation** embedding slave, cluster and port (`SLAVE:filemon CLUSTER:14/main PORT:5432`), so a pasted token cannot target the wrong instance',
                            '**Replication matrix** in the UI: `Slave | Engine | Instance | Port | Role | Status | Lag | Slot | Last error`, auto-refreshing',
                            'Test suite (`tests/replication_test.php`): 38 assertions across 12 scenarios, all read-only',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            '**CRITICO — Replicacion PostgreSQL:** `Convertir en Slave` podia **destruir datos** en hosts con varios clusters. El codigo derivaba la version del *cliente* `psql` (16) y el primer cluster listado (`main`), construyendo la ruta inexistente `/etc/postgresql/16/main`; despues ejecutaba `systemctl stop postgresql` (deteniendo **los 3 clusters**: 14/main, 14/panel y 16/musemind) y `rm -rf` sobre el directorio de datos resuelto por el puerto por defecto (5432), **borrando 14/main en caliente**',
                            '`setupPgSlave()` legacy queda **bloqueado**: todas las rutas que lo invocaban (boton manual, `auto-configure`, failover de cluster) devuelven un error seguro en lugar de borrar datos',
                            '`promotePgSlave()` **promovia el cluster equivocado** (derivaba `16/main` del cliente psql y caia al datadir del puerto 5432 = 14/main). Bloqueado y sustituido por `promotePgSlaveForCluster()` con cluster explicito',
                            'Eliminadas **7 llamadas** a `systemctl restart/reload postgresql` (paraguas) en los metodos legacy de master/sync/logical: ahora solo se reinicia el cluster del panel via `pg_ctlcluster`, nunca los tres',
                            '**MariaDB vs MySQL mezclados:** el codigo detectaba MariaDB pero le aplicaba opciones exclusivas de Oracle MySQL (`gtid_mode`, `enforce-gtid-consistency`, `MASTER_AUTO_POSITION`) que **impiden arrancar MariaDB 10.6**. Ahora se detecta el motor real via `SELECT VERSION()` y se usa la sintaxis correcta de cada uno: MariaDB (`gtid_strict_mode`, `MASTER_USE_GTID=slave_pos`) y MySQL 8 (`gtid_mode`, `SOURCE_AUTO_POSITION`). Ya no se consulta `@@gtid_mode` en MariaDB (no existe alli)',
                            'Aviso **critico de incompatibilidad** cuando master y slave son de familias distintas (p. ej. MariaDB 10.6 -> MySQL 8): se impide configurar replicacion binaria y se recomienda igualar el motor o sincronizar por dumps. Nunca se sustituye el motor automaticamente',
                            '**Dumps omitidos indebidamente:** `isStreamingActive()` colapsaba PostgreSQL en un unico booleano, de modo que un solo cluster replicando (p. ej. 14/main) **suprimia los dumps de los demas** (14/panel, 16/musemind). La decision es ahora **por instancia**, y los dumps logicos **nunca** se eliminan por tener streaming activo',
                            '**Monitorizacion ciega:** el estado de replicacion se leia solo desde la BD del panel (puerto 5433), sin ver 5432 ni 5434. Ahora cada cluster se consulta por **su propio puerto** y reporta rol, streaming, lag y slot de forma independiente',
                            'Las operaciones destructivas comprueban el **codigo de salida** real de `mv`/`rm` en lugar de reportar exito siempre; si el rollback falla, se avisa de forma explicita indicando donde estan los datos intactos',
                            'La contrasena del rol de replicacion se escapa como **literal SQL** (comillas duplicadas) en lugar de `escapeshellarg`, que corrompia contrasenas con comilla simple. Ademas, las contrasenas ya no aparecen en la linea de comandos: se usa un fichero `PGPASSFILE` con permisos `0600`',
                            'Seguridad de red: `listen_addresses` se limita a loopback + WireGuard (nunca `*`) y las entradas de `pg_hba.conf` se acotan a la IP `/32` de cada slave en WireGuard',
                        ],
                        'en' => [
                            '**CRITICAL — PostgreSQL replication:** `Convert to Slave` could **destroy data** on multi-cluster hosts. The code derived the *client* `psql` version (16) and the first listed cluster (`main`), building the nonexistent path `/etc/postgresql/16/main`; it then ran `systemctl stop postgresql` (stopping **all 3 clusters**: 14/main, 14/panel and 16/musemind) and `rm -rf` on the data directory resolved from the default port (5432), **wiping a live 14/main**',
                            'Legacy `setupPgSlave()` is now **blocked**: every caller (manual button, `auto-configure`, cluster failover) gets a safe error instead of a data wipe',
                            '`promotePgSlave()` **promoted the wrong cluster** (derived `16/main` from the psql client and fell back to the port-5432 datadir = 14/main). Blocked and replaced by `promotePgSlaveForCluster()` with an explicit cluster',
                            'Removed **7 umbrella** `systemctl restart/reload postgresql` calls from legacy master/sync/logical methods: only the panel cluster is restarted via `pg_ctlcluster`, never all three',
                            '**MariaDB vs MySQL mix-up:** the code detected MariaDB but applied Oracle-MySQL-only options (`gtid_mode`, `enforce-gtid-consistency`, `MASTER_AUTO_POSITION`) that **prevent MariaDB 10.6 from starting**. The real engine is now detected via `SELECT VERSION()` and each vendor gets its correct syntax: MariaDB (`gtid_strict_mode`, `MASTER_USE_GTID=slave_pos`) and MySQL 8 (`gtid_mode`, `SOURCE_AUTO_POSITION`). `@@gtid_mode` is no longer queried on MariaDB (it does not exist there)',
                            '**Critical incompatibility warning** when master and slave are different families (e.g. MariaDB 10.6 -> MySQL 8): binary replication is blocked and the panel recommends matching the engine or syncing via dumps. The engine is never swapped automatically',
                            '**Wrongly skipped dumps:** `isStreamingActive()` collapsed PostgreSQL into a single boolean, so one streaming cluster (e.g. 14/main) **suppressed dumps for the others** (14/panel, 16/musemind). The decision is now **per instance**, and logical dumps are **never** dropped just because streaming is active',
                            '**Blind monitoring:** replication state was read only from the panel DB (port 5433), never seeing 5432 or 5434. Each cluster is now queried on **its own port** and reports role, streaming, lag and slot independently',
                            'Destructive operations now check the real **exit code** of `mv`/`rm` instead of always reporting success; if the rollback fails, an explicit warning states where the intact data is',
                            'The replication role password is escaped as a **SQL literal** (doubled quotes) instead of `escapeshellarg`, which corrupted passwords containing a single quote. Passwords no longer appear in the command line either: a `0600` `PGPASSFILE` is used',
                            'Network hardening: `listen_addresses` is limited to loopback + WireGuard (never `*`) and `pg_hba.conf` entries are scoped to each slave WireGuard `/32`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.185',
                'date' => '2026-04-29',
                'badge' => 'danger',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`Settings > Updates`: la recarga automatica tras update ahora valida que la respuesta HTML del panel sea completa y estable antes de redirigir, evitando la pantalla en blanco puntual durante el reinicio del servicio',
                        ],
                        'en' => [
                            '`Settings > Updates`: post-update auto-reload now validates that the panel HTML response is complete and stable before redirecting, preventing occasional blank pages during service restart',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.184',
                'date' => '2026-04-28',
                'badge' => 'primary',
                'changes' => [
                    'changed' => [
                        'es' => [
                            'Licencia del panel actualizada a `Source Available (Provider Use)`: se permite uso comercial como operador de hosting para clientes propios',
                            'Se mantiene la restriccion de no revender/sublicenciar el software del panel ni ofrecerlo como white-label SaaS del propio panel',
                            '`MuseDock Portal` y add-ons comerciales siguen con licencia separada de pago',
                        ],
                        'en' => [
                            'Panel license updated to `Source Available (Provider Use)`: commercial use is allowed for hosting operators serving their own customers',
                            'Resale/sublicensing of the panel software and white-label SaaS of the panel itself remain prohibited',
                            '`MuseDock Portal` and commercial add-ons remain under a separate paid license',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'README actualizado con un resumen claro de derechos y limites de la nueva licencia',
                        ],
                        'en' => [
                            'README updated with a clear summary of rights and limits under the new license',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.183',
                'date' => '2026-04-28',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            'Docs: el hijo `Settings > DNS` ahora explica el flujo completo de `/settings/dns`: estado, proveedor, instalacion de modulo Caddy, credenciales JSON, activacion DNS-01, verificacion y rollback',
                            'Docs: el mapa de Settings usa icono propio para DNS y diferencia claramente `Settings > DNS` de `Settings > Cloudflare DNS`',
                        ],
                        'en' => [
                            'Docs: the `Settings > DNS` child guide now explains the full `/settings/dns` flow: status, provider, Caddy module installation, JSON credentials, DNS-01 activation, verification and rollback',
                            'Docs: the Settings map uses a dedicated DNS icon and clearly separates `Settings > DNS` from `Settings > Cloudflare DNS`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.182',
                'date' => '2026-04-28',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            '`Settings > DNS`: nueva seccion clara para configurar el proveedor DNS-01 del panel, instalar modulos Caddy y guardar credenciales del proveedor',
                            'Redireccion desde la URL legacy `/musedock/plugins/caddy-domain-manager/dns-accounts` hacia `/settings/dns` para evitar 404',
                            'Docs: `Settings > DNS` queda documentado y enlazado desde la guia TLS/DNS-01 del panel',
                        ],
                        'en' => [
                            '`Settings > DNS`: new clear section to configure the panel DNS-01 provider, install Caddy DNS modules and save provider credentials',
                            'Redirect from legacy URL `/musedock/plugins/caddy-domain-manager/dns-accounts` to `/settings/dns` to avoid 404',
                            'Docs: `Settings > DNS` is now documented and linked from the panel TLS/DNS-01 guide',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Las credenciales JSON nuevas para DNS-01 del panel se guardan cifradas, manteniendo compatibilidad con configuraciones antiguas en claro',
                            'Modales de confirmacion e inputs JSON de Caddy, Cron y Fail2Ban ajustados al tema oscuro para que password y textos sean legibles',
                        ],
                        'en' => [
                            'New panel DNS-01 JSON credentials are stored encrypted while keeping compatibility with legacy plain-text settings',
                            'Caddy, Cron and Fail2Ban confirmation modals and JSON inputs now match the dark theme so passwords and text remain readable',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.181',
                'date' => '2026-04-27',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Documentacion: nueva guia especial `TLS del panel: DNS-01, proxy naranja y puertos cerrados`, visible desde `/docs`, con ejemplos genericos para dominio/subdominio, certificados del panel, ACME HTTP-01/TLS-ALPN-01, DNS-01, proxy CDN y proveedores DNS',
                            '`Settings > Server` y documentacion de Firewall enlazan la guia para explicar que ocurre cuando 80/443 estan cerrados, cuando se usa asistencia ACME temporal y cuando conviene DNS-01',
                        ],
                        'en' => [
                            'Documentation: new special guide `Panel TLS: DNS-01, orange proxy and closed ports`, visible from `/docs`, with generic examples for domains/subdomains, panel certificates, ACME HTTP-01/TLS-ALPN-01, DNS-01, CDN proxy and DNS providers',
                            '`Settings > Server` and Firewall documentation now link to the guide to explain what happens when 80/443 are closed, when temporary ACME assist is used and when DNS-01 is preferable',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.180',
                'date' => '2026-04-27',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            '`Settings > Server`: instalador de modulos DNS para Caddy; compila con `xcaddy`, preserva modulos no estandar existentes, guarda backup, reinicia Caddy y hace rollback si el servicio no queda activo',
                            '`Settings > Server`: el flujo DNS-01 del panel puede instalar soporte para proveedores del catalogo MuseDock como Cloudflare, DigitalOcean, Route53, Hetzner, OVH, Vultr, Linode, Porkbun, Namecheap, Gandi, PowerDNS y RFC2136',
                        ],
                        'en' => [
                            '`Settings > Server`: DNS module installer for Caddy; builds with `xcaddy`, preserves existing non-standard modules, saves a backup, restarts Caddy and rolls back if the service does not stay active',
                            '`Settings > Server`: panel DNS-01 can install support for MuseDock catalog providers such as Cloudflare, DigitalOcean, Route53, Hetzner, OVH, Vultr, Linode, Porkbun, Namecheap, Gandi, PowerDNS and RFC2136',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.179',
                'date' => '2026-04-27',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`Settings > Server`: DNS-01 del TLS del panel ahora detecta proveedores instalados desde `caddy list-modules` y muestra un selector multi-proveedor real',
                            '`Settings > Server`: al guardar DNS-01 se valida que Caddy tenga cargado `dns.providers.<proveedor>` antes de aplicar la policy ACME',
                        ],
                        'en' => [
                            '`Settings > Server`: panel TLS DNS-01 now detects installed providers from `caddy list-modules` and shows a real multi-provider selector',
                            '`Settings > Server`: DNS-01 saves now validate that Caddy has `dns.providers.<provider>` loaded before applying the ACME policy',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.178',
                'date' => '2026-04-27',
                'badge' => 'danger',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`Settings > Server`: corrige el modal de asistencia ACME para que el boton `Abrir 80/443 y emitir certificado` no envie el formulario sin pedir password',
                            '`Settings > Server`: al guardar con HTTP-01/TLS-ALPN-01 y 80/443 cerrados, el aviso explica que se puede usar el bloque `Firewall y Let\'s Encrypt` o abrir temporalmente los puertos desde el propio modal',
                        ],
                        'en' => [
                            '`Settings > Server`: fixes the ACME assist modal so the `Open 80/443 and issue certificate` button cannot submit the form without asking for the password',
                            '`Settings > Server`: when saving with HTTP-01/TLS-ALPN-01 and 80/443 closed, the warning explains that the `Firewall and Let\'s Encrypt` block can be used or the ports can be opened temporarily from the modal',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.177',
                'date' => '2026-04-27',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            'Updater: cada ejecucion queda auditada en `storage/logs/update-audit.log`, `panel_log` y `panel_settings`; si falla, se envia notificacion de evento con run id, version y paso del fallo',
                            '`Settings > Updates`: muestra el ultimo estado auditado del updater, incluyendo error y run id cuando existan',
                        ],
                        'en' => [
                            'Updater: every run is audited in `storage/logs/update-audit.log`, `panel_log` and `panel_settings`; failures send an event notification with run id, version and failed step',
                            '`Settings > Updates`: shows the last audited updater status, including error and run id when available',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.176',
                'date' => '2026-04-27',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`Settings > Server`: la asistencia ACME ahora tiene boton explicito para abrir temporalmente 80/443 y emitir certificado, ademas del modal al guardar',
                        ],
                        'en' => [
                            '`Settings > Server`: ACME assist now has an explicit button to temporarily open 80/443 and issue the certificate, in addition to the Save modal',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.175',
                'date' => '2026-04-27',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`Settings > Server`: al guardar un dominio publico con Let\'s Encrypt HTTP-01/TLS-ALPN-01, el panel detecta si el firewall no tiene 80/443 abiertos a Internet',
                            'Nueva asistencia ACME: modal con password admin para abrir temporalmente 80/443 durante 30 minutos y retirar solo esas reglas despues',
                        ],
                        'en' => [
                            '`Settings > Server`: when saving a public panel domain with Let\'s Encrypt HTTP-01/TLS-ALPN-01, the panel detects whether firewall ports 80/443 are publicly open',
                            'New ACME assist flow: admin-password modal to temporarily open 80/443 for 30 minutes and remove only those rules afterwards',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.174',
                'date' => '2026-04-27',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Las policies ACME de dominios publicos del panel ya no incluyen fallback `internal`; el certificado interno queda limitado a acceso por IP/localhost',
                            'Evita que Chrome/HSTS reciba `ERR_CERT_AUTHORITY_INVALID` cuando ACME aun no ha emitido un certificado publico para el hostname',
                        ],
                        'en' => [
                            'ACME policies for public panel domains no longer include `internal` fallback; internal certificates are limited to IP/localhost access',
                            'Prevents Chrome/HSTS from receiving `ERR_CERT_AUTHORITY_INVALID` while ACME has not yet issued a public certificate for the hostname',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.173',
                'date' => '2026-04-27',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`Settings > Server`: el boton Guardar muestra spinner y queda deshabilitado mientras se guardan ajustes y se aplica Caddy/TLS',
                        ],
                        'en' => [
                            '`Settings > Server`: the Save button now shows a spinner and stays disabled while settings are saved and Caddy/TLS is applied',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.172',
                'date' => '2026-04-27',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`panel-domain-route` (`:8444`) y `panel-domain-https-route` (`:443`) ya no se detectan entre si como conflicto para el mismo hostname',
                        ],
                        'en' => [
                            '`panel-domain-route` (`:8444`) and `panel-domain-https-route` (`:443`) no longer detect each other as a conflict for the same hostname',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.171',
                'date' => '2026-04-27',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Las alertas de cluster ya no usan `PANEL_DOMAIN` ni el hostname de la maquina como dominio supuesto del panel',
                            'Las URLs del panel usan `panel_hostname` solo si fue configurado en `Settings > Server`; si no, caen a `server_ip`/IP detectada',
                        ],
                        'en' => [
                            'Cluster alerts no longer use `PANEL_DOMAIN` or the machine hostname as an assumed panel domain',
                            'Panel URLs use `panel_hostname` only when configured in `Settings > Server`; otherwise they fall back to `server_ip`/detected IP',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.170',
                'date' => '2026-04-27',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Al configurar un dominio publico del panel en `:8444`, Caddy crea tambien `panel-domain-https-route` en `:443` con redirect 308 hacia `:8444`',
                            'La ruta `:443` da a Caddy un anclaje estandar para TLS-ALPN/ACME y evita quedarse sirviendo certificado interno',
                            'No se crea la ruta `:443` si ya existe otra ruta Caddy para ese hostname, evitando pisar hostings manuales',
                        ],
                        'en' => [
                            'When a public panel domain is configured on `:8444`, Caddy also creates `panel-domain-https-route` on `:443` with a 308 redirect to `:8444`',
                            'The `:443` route gives Caddy a standard TLS-ALPN/ACME anchor and prevents it from staying on an internal certificate',
                            'The `:443` route is skipped if another Caddy route already owns that hostname, avoiding overwriting manual hostings',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.169',
                'date' => '2026-04-27',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`bin/update.sh`: primero regenera/reinicia el bloque persistente de IP del panel y despues ejecuta `repair-caddy-routes.php`, evitando que el reinicio de Caddy borre la ruta runtime del dominio recien creada',
                        ],
                        'en' => [
                            '`bin/update.sh`: persistent panel IP Caddyfile repair now runs before `repair-caddy-routes.php`, preventing the Caddy restart from wiping the freshly restored runtime domain route',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.168',
                'date' => '2026-04-27',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Los hostnames publicos del panel ya no quedan con policy `internal/self_signed`; se fuerza Let’s Encrypt HTTP-01/TLS-ALPN-01 para evitar bloqueos HSTS como `ERR_CERT_AUTHORITY_INVALID`',
                            '`repair-caddy-routes.php` corrige policies antiguas `internal` para dominios publicos del panel aunque la BD arrastre `panel_tls_mode=self_signed` desde el instalador',
                            'Si la ruta del dominio ya existe, el reparador vuelve a calentar TLS para disparar la obtencion/seleccion del certificado publico',
                            '`Settings > Server` muestra Let’s Encrypt como modo recomendado cuando hay dominio del panel configurado y sugiere email ACME desde admin/notificaciones',
                        ],
                        'en' => [
                            'Public panel hostnames no longer remain on `internal/self_signed` policy; Let’s Encrypt HTTP-01/TLS-ALPN-01 is forced to avoid HSTS blocks like `ERR_CERT_AUTHORITY_INVALID`',
                            '`repair-caddy-routes.php` fixes old `internal` policies for public panel domains even when DB still carries installer-era `panel_tls_mode=self_signed`',
                            'When the domain route already exists, repair warms TLS again to trigger public certificate obtain/selection',
                            '`Settings > Server` shows Let’s Encrypt as the recommended mode when a panel domain is configured and suggests ACME email from admin/notifications',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.167',
                'date' => '2026-04-27',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`repair-caddy-routes.php` y el worker reponen `panel-fallback-route` en el servidor Caddy que realmente escucha `PANEL_PORT`, incluido `srv1` generado desde Caddyfile',
                            'El acceso directo por IP a `https://IP:8444/` vuelve a quedar disponible para slaves sin subdominio configurado, con TLS interno/autofirmado',
                            'La ruta fallback queda limitada a IPs detectadas y `localhost`, sin abrir un catch-all para cualquier hostname en `:8444`',
                        ],
                        'en' => [
                            '`repair-caddy-routes.php` and the worker now restore `panel-fallback-route` in the Caddy server that actually owns `PANEL_PORT`, including Caddyfile-generated `srv1`',
                            'Direct IP access to `https://IP:8444/` remains available for slaves without a configured subdomain, using internal/self-signed TLS',
                            'The fallback route is limited to detected IPs and `localhost`, avoiding an unnecessary catch-all for any hostname on `:8444`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.166',
                'date' => '2026-04-27',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`Settings > Server`: el dominio del panel ahora crea `panel-domain-route` en el servidor Caddy que escucha `PANEL_PORT` aunque sea `srv1` generado desde Caddyfile, siempre que proxyee al panel interno',
                            'La UI solo muestra `Acceso recomendado` cuando la ruta Caddy se ha aplicado realmente',
                            '`repair-caddy-routes.php` y `cluster-worker.php` reponen la ruta del dominio del panel tras reload/reinicio de Caddy sin tocar rutas manuales existentes',
                            '`install.sh` y `bin/update.sh` instalan un hook systemd para ejecutar el reparador tras `caddy start/reload`',
                        ],
                        'en' => [
                            '`Settings > Server`: panel domain now creates `panel-domain-route` in the Caddy server that owns `PANEL_PORT`, even when it is Caddyfile-generated `srv1`, as long as it proxies to the internal panel',
                            'The UI now shows `Recommended access` only when the Caddy route was actually applied',
                            '`repair-caddy-routes.php` and `cluster-worker.php` restore the panel domain route after Caddy reload/restart without touching existing manual routes',
                            '`install.sh` and `bin/update.sh` install a systemd hook to run the repair script after `caddy start/reload`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.165',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'added' => [
                        'es' => [
                            '`Settings > Cron`: nuevo bloque `Exportar / Importar configuracion (JSON)` con confirmacion y password admin',
                            '`Settings > Caddy`: nuevo bloque `Exportar / Importar configuracion (JSON)` para backup/restauracion completa desde API',
                            '`Settings > Fail2Ban`: nuevo bloque `Exportar / Importar configuracion (JSON)` para whitelist + configuracion musedock',
                            'Nuevos endpoints: `POST /settings/crons/export|import`, `POST /settings/caddy/export|import`, `POST /settings/fail2ban/export|import`',
                        ],
                        'en' => [
                            '`Settings > Cron`: new `Export / Import configuration (JSON)` block with admin-password confirmation',
                            '`Settings > Caddy`: new `Export / Import configuration (JSON)` block for full API backup/restore',
                            '`Settings > Fail2Ban`: new `Export / Import configuration (JSON)` block for whitelist + musedock config',
                            'New endpoints: `POST /settings/crons/export|import`, `POST /settings/caddy/export|import`, `POST /settings/fail2ban/export|import`',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Imports protegidos con modal SweetAlert + password admin para reducir cambios accidentales',
                            '`/docs/settings/{fail2ban|cron|caddy}` actualizado con procedimiento operativo de export/import y rollback',
                            'README actualizado para reflejar export/import JSON en Fail2Ban, Cron y Caddy',
                        ],
                        'en' => [
                            'Imports are now protected by SweetAlert confirmation + admin password to reduce accidental changes',
                            '`/docs/settings/{fail2ban|cron|caddy}` updated with export/import and rollback operational guidance',
                            'README updated to reflect JSON export/import support in Fail2Ban, Cron, and Caddy',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.164',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            'README modernizado y alineado con el estado real del panel (monitoring, firewall, fail2ban, seguridad/MFA, cluster, docs internas)',
                            'README: nueva seccion de actualizacion shell con bloques copy/paste para nodo unico y para varios nodos (master/slaves)',
                            'README: anadida verificacion post-update y referencia clara a `Settings > Updates` para update desde web',
                            'README: limpieza de contenido antiguo para evitar desalineacion con funcionalidades actuales',
                        ],
                        'en' => [
                            'README modernized and aligned with the panel current scope (monitoring, firewall, fail2ban, security/MFA, cluster, internal docs)',
                            'README: new shell update section with copy/paste blocks for single-node and multi-node (master/slaves) updates',
                            'README: added post-update verification and clear reference to `Settings > Updates` for web-based updates',
                            'README: legacy content cleanup to avoid mismatch with current features',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.163',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Docs: nueva guia especial `/docs/profile-mfa` con configuracion MFA paso a paso (móvil/PC), uso diario, recuperacion y procedimiento de emergencia por base de datos',
                            'Profile: nuevo boton `Guia` en la tarjeta `Autenticacion MFA (TOTP)` con acceso directo a `/docs/profile-mfa`',
                        ],
                        'en' => [
                            'Docs: new special guide `/docs/profile-mfa` covering step-by-step MFA setup (mobile/desktop), daily usage, recovery, and emergency DB unlock procedure',
                            'Profile: new `Guide` button in the `MFA Authentication (TOTP)` card with direct access to `/docs/profile-mfa`',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Login: campo de contraseña con boton ojo para mostrar/ocultar password en `/login`',
                        ],
                        'en' => [
                            'Login: password field now includes an eye button to show/hide password on `/login`',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Monitor collector (`FIREWALL_CHANGED`): ya no dispara alerta externa cuando el unico cambio en firewall corresponde a bans dinamicos por IP de Fail2Ban',
                        ],
                        'en' => [
                            'Monitor collector (`FIREWALL_CHANGED`): no longer emits external alerts when the only firewall change is dynamic per-IP Fail2Ban ban/unban activity',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.162',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Security: nueva auditoria de hardening del host con fix 1 clic (sshd, fail2ban, sysctl y permisos `/root/.ssh`) en `/settings/security`',
                            'Security: nueva politica de puertos TCP publicos esperados en `/settings/security` para detectar exposicion inesperada',
                            'Auth/Profile: soporte MFA TOTP para admins (setup, activar, desactivar, login MFA) y opcion de MFA obligatoria global',
                            'Auth/Security: registro de eventos de login admin con deteccion de anomalia por IP/ASN/pais y alerta `LOGIN_ANOMALY`',
                            'Monitor collector: nuevos eventos `SECURITY_HARDENING`, `CONFIG_DRIFT` y `PORT_EXPOSURE` con anti-spam y envio email por cooldown',
                            'Firewall: nuevo lockdown temporal de emergencia en `/settings/firewall` con password admin, auto-expiracion y alertas de expiracion/error',
                            'Docs: nueva guia especial de seguridad operativa en `/docs/security-operations` + actualizacion de guias Firewall/Settings',
                        ],
                        'en' => [
                            'Security: new host hardening audit with one-click fix (sshd, fail2ban, sysctl and `/root/.ssh` permissions) in `/settings/security`',
                            'Security: new expected public TCP ports policy in `/settings/security` to detect unexpected exposure',
                            'Auth/Profile: TOTP MFA support for admins (setup, enable, disable, MFA login) and global required-MFA option',
                            'Auth/Security: admin login event tracking with anomaly detection by IP/ASN/country and `LOGIN_ANOMALY` alert',
                            'Monitor collector: new `SECURITY_HARDENING`, `CONFIG_DRIFT` and `PORT_EXPOSURE` events with anti-spam and cooldown-based email',
                            'Firewall: new emergency temporary lockdown in `/settings/firewall` with admin-password confirmation, auto-expiry and expiry/error alerts',
                            'Docs: new special security operations guide at `/docs/security-operations` + updated Firewall/Settings docs',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Updater (`bin/update.sh`): ahora ejecuta un warm-up de `monitor-collector.php` tras actualizar para inicializar watchers sin esperar al cron',
                            'Updates UI: documenta que el update web/shell incluye warm-up del collector',
                            'Notifications: nuevos switches de eventos de seguridad en `/settings/notifications` para hardening/drift/exposure/login anomaly',
                            'Firewall watcher: ahora adjunta diff resumido de cambios reales en reglas para facilitar diagnostico',
                        ],
                        'en' => [
                            'Updater (`bin/update.sh`): now runs a `monitor-collector.php` warm-up after update so watchers initialize immediately (no cron wait)',
                            'Updates UI: now documents that web/shell update includes collector warm-up',
                            'Notifications: new security-event switches in `/settings/notifications` for hardening/drift/exposure/login anomaly',
                            'Firewall watcher: now includes a concise diff of real rule changes for easier diagnostics',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Firewall watch (`FIREWALL_CHANGED`): eliminado ruido por falsos positivos debidos a timestamps y contadores de `iptables-save`/`ip6tables-save`',
                            'Firewall fingerprint: hash normalizado (ignora `Generated/Completed` y counters de cadenas) para alertar solo ante cambios de reglas/politicas reales',
                            'Security settings: añadido `verifyCsrf()` en guardado de seguridad y aplicacion de hardening para consistencia de seguridad en POSTs',
                        ],
                        'en' => [
                            'Firewall watch (`FIREWALL_CHANGED`): removed noisy false positives caused by `iptables-save`/`ip6tables-save` timestamps and counters',
                            'Firewall fingerprint: normalized hashing (ignores `Generated/Completed` metadata and chain counters) to alert only on real rule/policy changes',
                            'Security settings: added `verifyCsrf()` on security save and hardening apply actions for consistent POST protection',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.161',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Firewall > Interfaces de red: nueva acción por fila para activar/desactivar IPv6 por interfaz desde el panel (solo IPv6, IPv4 nunca se modifica), con confirmación y password admin',
                            'Firewall > Auditoría de seguridad: nueva detección de exposición IPv6 cuando hay IPv6 activa y no hay protección efectiva en ip6tables (sin reglas INPUT o política INPUT=ACCEPT)',
                            'Firewall > Auditoría de seguridad: nuevo fix directo `Bloquear IPv6 por defecto` para aplicar baseline seguro IPv6 (INPUT/FORWARD DROP, OUTPUT ACCEPT + reglas base)',
                        ],
                        'en' => [
                            'Firewall > Network interfaces: new per-row action to enable/disable IPv6 per interface from the panel (IPv6 only, IPv4 is never modified), with admin-password confirmation',
                            'Firewall > Security audit: new IPv6 exposure detection when IPv6 is active and ip6tables protection is not effective (no INPUT rules or INPUT policy=ACCEPT)',
                            'Firewall > Security audit: new direct fix `Block IPv6 by default` to apply a safe IPv6 baseline (INPUT/FORWARD DROP, OUTPUT ACCEPT + base rules)',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Firewall > Interfaces: cuando una interfaz no muestra dirección IPv6 global, se añade fila IPv6 sintética para seguir pudiendo gestionar su estado desde UI',
                            'Docs: ampliada `/docs/firewall-operations` con sección específica de gestión IPv6 por interfaz y criterio de auditoría/fix IPv6',
                        ],
                        'en' => [
                            'Firewall > Interfaces: when an interface has no visible global IPv6 address, a synthetic IPv6 row is added so its state can still be managed from UI',
                            'Docs: expanded `/docs/firewall-operations` with a dedicated IPv6-per-interface management section and IPv6 audit/fix criteria',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.160',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Firewall > Auditoría de seguridad: los avisos de puertos sensibles abiertos (ej. SSH 22 a 0.0.0.0/0) ahora incluyen acción directa `Corregir` para borrar la regla afectada',
                            'Firewall > Auditoría de seguridad: los avisos muestran `Regla #N` en el título para evitar confusión cuando aparecen múltiples entradas similares (IPv4/IPv6 o reglas duplicadas)',
                            'Fail2Ban > IPs baneadas actualmente: botones `Desbanear` y `Whitelist` alineados horizontalmente en la columna de acciones (sin salto vertical)',
                        ],
                        'en' => [
                            'Firewall > Security audit: sensitive-port warnings (e.g. SSH 22 exposed to 0.0.0.0/0) now include a direct `Fix` action to delete the affected rule',
                            'Firewall > Security audit: warnings now show `Rule #N` in the title to avoid confusion when multiple similar entries appear (IPv4/IPv6 or duplicate rules)',
                            'Fail2Ban > Currently banned IPs: `Unban` and `Whitelist` buttons are now horizontally aligned in the actions column (no vertical stacking)',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.159',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Monitor: nuevo banner superior de `Sync degradado` con enlace directo a `/settings/cluster#archivos` y botón de acción rápida `Reintentar SSH sync` sin recargar página',
                            'Monitor: nuevo ajuste de sensibilidad de alertas (`Alta/Normal/Baja`) en Alert Settings; el anti-spam por tipo pasa a cooldown configurable (2m / 5m / 15m)',
                            'Cluster > Archivos: nuevas acciones `Autocorregir (contener)` y `Reintentar sync SSH`, con endpoints dedicados (`/settings/cluster/lsyncd-autofix` y `/settings/cluster/lsyncd-retry`)',
                            'Firewall: nuevo módulo de `Snapshots completos` (guardar/aplicar/eliminar) basado en estado real (`iptables-save`/`iptables-restore`)',
                            'Firewall: `Exportar/Importar configuración` en JSON para mover reglas entre nodos (append o replace) y facilitar despliegues en slaves',
                            'Firewall: `Presets de reglas` (guardar/aplicar/eliminar) para reutilizar reglas frecuentes desde el panel',
                            'Docs: nuevas guías visibles en `/docs`: `/docs/firewall-operations` y `/docs/sync-archivos-lsyncd`',
                        ],
                        'en' => [
                            'Monitor: new top `Sync degraded` banner with direct link to `/settings/cluster#archivos` and a quick `Retry SSH sync` action button without page reload',
                            'Monitor: new alert sensitivity setting (`High/Normal/Low`) in Alert Settings; per-type anti-spam now uses configurable cooldown (2m / 5m / 15m)',
                            'Cluster > Files: new `Auto-fix (contain)` and `Retry SSH sync` actions, with dedicated endpoints (`/settings/cluster/lsyncd-autofix` and `/settings/cluster/lsyncd-retry`)',
                            'Firewall: new `Full snapshots` module (save/apply/delete) based on real state (`iptables-save`/`iptables-restore`)',
                            'Firewall: JSON `Export/Import configuration` to move rules across nodes (append or replace) and simplify slave deployments',
                            'Firewall: `Rule presets` (save/apply/delete) to reuse common rules directly from the panel',
                            'Docs: new guides now visible in `/docs`: `/docs/firewall-operations` and `/docs/sync-archivos-lsyncd`',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Monitor: contador y campana de alertas no reconocidas se actualizan en vivo mediante polling, sin necesidad de recargar',
                            'Cluster/lsyncd: health check ampliado con métricas de `RSS`, tamaño de cola/eventos, tamaño de logs y validación de conectividad SSH/API por nodo',
                            'File Sync/SSH: pruebas y sincronización endurecidas para clave pública (BatchMode, sin password prompts, IdentitiesOnly, UserKnownHostsFile controlado)',
                            'Monitor collector + `du-throttled`: límites de CPU/IO parametrizables (`run/pause ms`) y escaneo de disco configurable para reducir ruido y picos sostenidos',
                            'Firewall audit: ahora detecta también reglas manuales de iptables fuera de UFW (incluyendo `ACCEPT` global y puertos sensibles abiertos)',
                            'UI global: estandarización de modales con SweetAlert y conversión automática de `confirm()` legacy para evitar modales JS inconsistentes',
                            'UI global: bloques `<pre><code>` con botón de copia automático en toda la app',
                        ],
                        'en' => [
                            'Monitor: unacknowledged alert counter and bell now update live via polling, without reload',
                            'Cluster/lsyncd: expanded health checks with `RSS`, queue/event size, log size and per-node SSH/API reachability validation',
                            'File Sync/SSH: hardened tests and sync path for public-key auth (BatchMode, no password prompts, IdentitiesOnly, controlled UserKnownHostsFile)',
                            'Monitor collector + `du-throttled`: configurable CPU/IO throttling (`run/pause ms`) and configurable disk scan cadence to reduce noise and sustained spikes',
                            'Firewall audit: now also detects manual iptables rules outside UFW (including global `ACCEPT` and exposed sensitive ports)',
                            'Global UI: standardized SweetAlert modals and automatic upgrade of legacy `confirm()` flows to avoid inconsistent JS modals',
                            'Global UI: automatic copy button for `<pre><code>` blocks across the app',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Fail2Ban WordPress: filtro actualizado para excluir tráfico legítimo de Jetpack en `xmlrpc.php` y reducir falsos positivos',
                            'Fail2Ban WordPress: ajuste de dureza de jail (`maxretry` 10→8, `bantime` 3600→7200) para abuso sostenido en `wp-login/xmlrpc`',
                            'Fail2Ban UI: al eliminar IP de whitelist vuelve a mostrar confirmación modal consistente',
                            'Docs/Settings map: renombrado para retirar `FileMon` en títulos visibles, quedando `Sync de archivos (lsyncd)`',
                        ],
                        'en' => [
                            'Fail2Ban WordPress: filter updated to ignore legitimate Jetpack traffic on `xmlrpc.php`, reducing false positives',
                            'Fail2Ban WordPress: stricter jail tuning (`maxretry` 10→8, `bantime` 3600→7200) for sustained `wp-login/xmlrpc` abuse',
                            'Fail2Ban UI: whitelist IP removal now consistently shows a confirmation modal again',
                            'Docs/Settings map: renamed visible titles to remove `FileMon`, keeping `Sync de archivos (lsyncd)`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.158',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Docs: nueva guia especial `/docs/default-backups` explicando backups por defecto del sistema: BD del panel, Caddy, `last-known-good`, snapshots de instalacion, retenciones, restauracion y limites',
                        ],
                        'en' => [
                            'Docs: new special guide `/docs/default-backups` explaining default system backups: panel DB, Caddy, `last-known-good`, install snapshots, retention, restore and limits',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.157',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Nuevo `bin/backup-caddy-config.sh`: guarda snapshots de `/etc/caddy/Caddyfile`, conserva 15 dias por defecto y mantiene una copia `last-known-good` validada con `caddy validate`',
                            '`install.sh` y `bin/update.sh`: instalan `/etc/cron.d/musedock-caddy-backup` para backup diario de Caddy y crean snapshot inmediato',
                            'Docs/Bugs: nuevo articulo `Backups de Caddy y reconstruccion sin backup`, con politica de retencion, restauracion y reconstruccion manual desde `/var/www/vhosts`',
                        ],
                        'en' => [
                            'New `bin/backup-caddy-config.sh`: stores `/etc/caddy/Caddyfile` snapshots, keeps 15 days by default and maintains a `last-known-good` copy validated with `caddy validate`',
                            '`install.sh` and `bin/update.sh`: install `/etc/cron.d/musedock-caddy-backup` for daily Caddy backups and create an immediate snapshot',
                            'Docs/Bugs: new `Caddy backups and reconstruction without backups` article, covering retention policy, restore and manual reconstruction from `/var/www/vhosts`',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            '`install.sh`: crea snapshot de Caddy antes de entrar en el paso de configuracion Caddy',
                            '`bin/repair-panel-tls.sh`: ejecuta un snapshot de Caddy antes de reescribir el Caddyfile',
                        ],
                        'en' => [
                            '`install.sh`: creates a Caddy snapshot before entering the Caddy configuration step',
                            '`bin/repair-panel-tls.sh`: runs a Caddy snapshot before rewriting the Caddyfile',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.156',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Docs/Bugs: nueva guia `Restaurar Caddy/web tras reinstalacion accidental`, con diagnostico, restauracion desde backups, permisos Caddyfile y reconstruccion si no hubiese backup',
                        ],
                        'en' => [
                            'Docs/Bugs: new `Restore Caddy/web after accidental reinstall` guide, covering diagnosis, backup restore, Caddyfile permissions and reconstruction when no backup exists',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.155',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`bin/repair-panel-tls.sh`: fuerza `/etc/caddy/Caddyfile` a `root:root 0644` tras escribir o restaurar, corrigiendo `open /etc/caddy/Caddyfile: permission denied` cuando Caddy corre como usuario `caddy`',
                            '`install.sh`: normaliza permisos del Caddyfile generado o restaurado para que `systemd` pueda arrancar Caddy',
                        ],
                        'en' => [
                            '`bin/repair-panel-tls.sh`: forces `/etc/caddy/Caddyfile` to `root:root 0644` after writing or restoring it, fixing `open /etc/caddy/Caddyfile: permission denied` when Caddy runs as user `caddy`',
                            '`install.sh`: normalizes permissions on generated or restored Caddyfiles so `systemd` can start Caddy',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.154',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`bin/repair-panel-tls.sh`: si Caddy valida pero no arranca, restaura automaticamente el Caddyfile anterior y muestra `systemctl/journalctl` para no dejar el panel sin listener',
                            '`install.sh`: si el Caddyfile generado valida pero el servicio no reinicia, intenta restaurar el ultimo backup de Caddyfile',
                        ],
                        'en' => [
                            '`bin/repair-panel-tls.sh`: if Caddy validates but fails to start, it automatically restores the previous Caddyfile and shows `systemctl/journalctl` output so the panel is not left without a listener',
                            '`install.sh`: if the generated Caddyfile validates but the service fails to restart, it tries to restore the latest Caddyfile backup',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.153',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`install.sh`: `Reconfigurar Caddy` tambien exige confirmacion exacta `RECONFIGURAR CADDY` cuando detecta dominios/rutas existentes, evitando sobrescrituras accidentales de sitios',
                            '`install.sh`: el health check PostgreSQL usa el `DB_HOST` real del panel, incluido `/var/run/postgresql`, en vez de forzar siempre `127.0.0.1`',
                        ],
                        'en' => [
                            '`install.sh`: `Reconfigure Caddy` also requires exact `RECONFIGURAR CADDY` confirmation when existing domains/routes are detected, preventing accidental site overwrites',
                            '`install.sh`: PostgreSQL health check uses the panel real `DB_HOST`, including `/var/run/postgresql`, instead of always forcing `127.0.0.1`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.152',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`bin/repair-panel-tls.sh`: valida Caddyfiles temporales con `--adapter caddyfile`, evitando el error `config is not valid JSON`',
                            '`install.sh`: el modo `Reinstalar` queda protegido si el panel existente parece operativo; exige escribir `REINSTALAR` para evitar reinstalaciones accidentales',
                            '`install.sh`: corregida URL corrupta del health check en modo `Solo verificar`',
                        ],
                        'en' => [
                            '`bin/repair-panel-tls.sh`: validates temporary Caddyfiles with `--adapter caddyfile`, avoiding the `config is not valid JSON` error',
                            '`install.sh`: `Reinstall` mode is protected when the existing panel appears operational; it requires typing `REINSTALAR` to avoid accidental reinstalls',
                            '`install.sh`: fixed a corrupted health-check URL in `Verify only` mode',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.151',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`Database::connect()`: usa `connect_timeout` configurable (`DB_CONNECT_TIMEOUT`, 5s por defecto) para que una conexion PostgreSQL colgada no bloquee todo el panel',
                            '`Database::connect()`: si `DB_HOST=127.0.0.1/localhost` falla y existe socket local PostgreSQL, intenta `/var/run/postgresql` antes de romper la request',
                        ],
                        'en' => [
                            '`Database::connect()`: uses configurable `connect_timeout` (`DB_CONNECT_TIMEOUT`, 5s default) so a hung PostgreSQL connection does not block the whole panel',
                            '`Database::connect()`: if `DB_HOST=127.0.0.1/localhost` fails and the local PostgreSQL socket exists, it tries `/var/run/postgresql` before failing the request',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.150',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`install.sh`: el health check ya no aborta por `curl` timeout cuando Caddy/HTTPS `8444` no responde; valida primero el panel interno `127.0.0.1:PANEL_INTERNAL_PORT`',
                            '`install.sh`: textos de Caddy actualizados para no decir que cae a PHP directo en `8444`; el panel queda interno y requiere reparar Caddy/TLS para acceso publico',
                        ],
                        'en' => [
                            '`install.sh`: health check no longer aborts on `curl` timeout when Caddy/HTTPS `8444` does not respond; it validates the internal panel first on `127.0.0.1:PANEL_INTERNAL_PORT`',
                            '`install.sh`: Caddy messages updated so they no longer say it falls back to direct PHP on `8444`; the panel stays internal and public access requires Caddy/TLS repair',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.149',
                'date' => '2026-04-26',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`install.sh`: si `psql` por TCP a `127.0.0.1:5433` hace timeout pero PostgreSQL escucha, el instalador prueba socket Unix `/var/run/postgresql` y guarda `DB_HOST=/var/run/postgresql` si funciona',
                            '`install.sh`: en reinstalaciones ya migradas a `5433`, vuelve a normalizar `pg_hba.conf` con reglas `local` y `host` especificas para el usuario del panel antes de aplicar `schema.sql`',
                        ],
                        'en' => [
                            '`install.sh`: if TCP `psql` to `127.0.0.1:5433` times out but PostgreSQL is listening, the installer tries Unix socket `/var/run/postgresql` and stores `DB_HOST=/var/run/postgresql` when it works',
                            '`install.sh`: on reinstalls already migrated to `5433`, it normalizes `pg_hba.conf` again with specific `local` and `host` rules for the panel user before applying `schema.sql`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.148',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`install.sh`: los checks de PostgreSQL `panel/5433` ya no dependen exclusivamente de `pg_isready`; si `ss` confirma que el puerto local escucha, la reinstalacion continua y `psql` valida credenciales en el paso siguiente',
                            '`bin/update.sh`: mismo fallback para updates, evitando falsos negativos cuando PostgreSQL esta online pero `pg_isready` falla por configuracion local de sockets/stats/localhost',
                        ],
                        'en' => [
                            '`install.sh`: PostgreSQL `panel/5433` checks no longer depend exclusively on `pg_isready`; if `ss` confirms the local port is listening, reinstall continues and `psql` validates credentials in the next step',
                            '`bin/update.sh`: same fallback for updates, avoiding false negatives when PostgreSQL is online but `pg_isready` fails due to local sockets/stats/localhost configuration',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.147',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`/settings/updates`: tras un update con `updated=1`, la pagina usa cache local y no depende de una consulta remota inmediata a GitHub, evitando pantalla en blanco si DNS/red esta lenta tras el reinicio',
                            '`/settings/updates`: la vista y el endpoint JSON capturan errores temporales de estado/check y muestran salida controlada en vez de romper la pagina',
                        ],
                        'en' => [
                            '`/settings/updates`: after an update with `updated=1`, the page uses local cache and does not depend on an immediate remote GitHub check, avoiding blank screens if DNS/network is slow after restart',
                            '`/settings/updates`: the view and JSON endpoint catch temporary status/check errors and show controlled output instead of breaking the page',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.146',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`install.sh`: al elegir `Reinstalar`, ejecuta un preflight inmediato de servicios existentes; si PostgreSQL `panel` en `5433` no responde, intenta arrancar/reiniciar el cluster antes de iniciar pasos pesados',
                            '`install.sh`: el paso PostgreSQL reinicia el cluster `panel` cuando figura `online` pero no acepta conexiones, y acota `pg_ctlcluster`/`pg_createcluster` con timeout para evitar bloqueos largos',
                        ],
                        'en' => [
                            '`install.sh`: when `Reinstall` is selected, it runs an immediate existing-services preflight; if PostgreSQL `panel` on `5433` is not reachable, it tries to start/restart the cluster before heavy steps begin',
                            '`install.sh`: the PostgreSQL step restarts the `panel` cluster when it is marked `online` but does not accept connections, and caps `pg_ctlcluster`/`pg_createcluster` with timeouts to avoid long hangs',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.145',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'TLS admin/cluster: el bloque Caddy del panel ahora incluye todas las IPv4 locales del nodo, incluyendo IP privada/WireGuard `10.x.x.x`, evitando `tlsv1 alert internal error` cuando el cluster conecta a `https://10.x.x.x:8444`',
                            '`install.sh`, `bin/update.sh` y `bin/repair-panel-tls.sh`: generan site labels Caddy multi-IP para IP publica, IPs privadas, `127.0.0.1` y `localhost`',
                        ],
                        'en' => [
                            'Admin/cluster TLS: the panel Caddy block now includes all local IPv4 addresses, including private/WireGuard `10.x.x.x`, preventing `tlsv1 alert internal error` when the cluster connects to `https://10.x.x.x:8444`',
                            '`install.sh`, `bin/update.sh` and `bin/repair-panel-tls.sh`: generate multi-IP Caddy site labels for public IP, private IPs, `127.0.0.1` and `localhost`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.144',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`cluster-worker.php`: los slaves ya no envian alerta de `Master caido` si su propio panel local falla HTTPS en `https://127.0.0.1:PANEL_PORT`; esto evita falsos positivos cuando `8444` esta abierto pero degradado a HTTP plano',
                        ],
                        'en' => [
                            '`cluster-worker.php`: slaves no longer send `Master down` alerts if their own local panel fails HTTPS on `https://127.0.0.1:PANEL_PORT`; this avoids false positives when `8444` is open but degraded to plain HTTP',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.143',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Nuevo `bin/repair-panel-tls.sh`: reparador SSH independiente para recuperar `https://IP:8444` cuando aparece `ERR_SSL_PROTOCOL_ERROR`, sin depender de la BD ni del panel web',
                        ],
                        'en' => [
                            'New `bin/repair-panel-tls.sh`: standalone SSH repair tool to recover `https://IP:8444` when `ERR_SSL_PROTOCOL_ERROR` appears, without depending on the DB or web panel',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'El reparador TLS del panel reconstruye el bloque Caddy `https://IP:PANEL_PORT` con `tls internal`, preserva bloques no-panel, elimina override `--resume`, valida Caddy y verifica HTTPS local',
                        ],
                        'en' => [
                            'Panel TLS repair rebuilds the Caddy `https://IP:PANEL_PORT` block with `tls internal`, preserves non-panel blocks, removes the `--resume` override, validates Caddy and verifies local HTTPS',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.142',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`install.sh`: preflight rapido de PostgreSQL `panel` en `5433` con `pg_isready -t 1`, evitando esperas largas si el cluster ya esta operativo',
                            '`install.sh`: al reinstalar, si el cluster `panel` esta parado se intenta arrancar y se espera maximo 5s; si no responde, se muestran comandos de diagnostico en vez de bloquearse en `psql`',
                            '`install.sh`: las conexiones criticas a PostgreSQL usan `PGCONNECT_TIMEOUT=5` y el arranque global de PostgreSQL queda acotado a 30s',
                        ],
                        'en' => [
                            '`install.sh`: fast PostgreSQL `panel` preflight on `5433` using `pg_isready -t 1`, avoiding long waits when the cluster is already operational',
                            '`install.sh`: during reinstall, if the `panel` cluster is stopped it tries to start it and waits at most 5s; if it still does not respond, it prints diagnostics instead of blocking in `psql`',
                            '`install.sh`: critical PostgreSQL connections use `PGCONNECT_TIMEOUT=5` and global PostgreSQL startup is capped at 30s',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.141',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`bin/update.sh`: antes de migrar comprueba si PostgreSQL del panel responde y, en instalaciones locales, intenta arrancar el cluster `panel` si esta parado',
                            '`bin/update.sh`: si la BD sigue inaccesible, muestra diagnostico operativo (`pg_lsclusters`, `systemctl`, logs PostgreSQL) y recomienda reinstalar solo cuando la instalacion quedo parcial',
                        ],
                        'en' => [
                            '`bin/update.sh`: before migrations it checks whether the panel PostgreSQL is reachable and, on local installs, tries to start the `panel` cluster if it is stopped',
                            '`bin/update.sh`: if the DB is still unreachable, it prints operational diagnostics (`pg_lsclusters`, `systemctl`, PostgreSQL logs) and recommends reinstall only when the install was left partial',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.140',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`install.sh`: la cabecera del instalador usa la version real del panel desde `config/panel.php` en vez de `v0.1.0`',
                            '`install.sh`: el temporizador de pasos se pausa mientras espera respuestas interactivas, evitando latidos falsos durante prompts',
                            '`install.sh`: los checks de rutas de Caddy usan timeout corto para no bloquear varios minutos si la API admin local esta lenta o no responde',
                        ],
                        'en' => [
                            '`install.sh`: installer banner now uses the real panel version from `config/panel.php` instead of `v0.1.0`',
                            '`install.sh`: step timer pauses while waiting for interactive answers, avoiding false heartbeat messages during prompts',
                            '`install.sh`: Caddy route checks use short timeouts to avoid blocking for minutes if the local admin API is slow or unavailable',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.139',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`install.sh`: instalaciones parciales ya no dejan desincronizado el password de PostgreSQL; si el rol `musedock_panel` ya existe, se actualiza con el `DB_PASS` actual',
                            '`install.sh`: si la BD `musedock_panel` ya existe, se normaliza el owner antes de aplicar esquema',
                            '`install.sh`: la aplicacion de `database/schema.sql` deja log en `/tmp/musedock-panel-install-schema.log` y muestra el error real de `psql` en vez de morir silenciosamente',
                        ],
                        'en' => [
                            '`install.sh`: partial installs no longer leave the PostgreSQL password out of sync; if role `musedock_panel` already exists, it is updated with the current `DB_PASS`',
                            '`install.sh`: if database `musedock_panel` already exists, ownership is normalized before applying the schema',
                            '`install.sh`: applying `database/schema.sql` logs to `/tmp/musedock-panel-install-schema.log` and shows the real `psql` error instead of dying silently',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.138',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`install.sh`: temporizador visible por paso; cada `OK`/warning muestra tiempo transcurrido del paso',
                            '`install.sh`: pasos largos imprimen un latido cada 30 segundos con tiempo del paso y tiempo total para evitar sensacion de bloqueo durante APT/PHP/PostgreSQL',
                        ],
                        'en' => [
                            '`install.sh`: visible per-step timer; every OK/warning shows elapsed time for the current step',
                            '`install.sh`: long steps print a heartbeat every 30 seconds with step elapsed time and total time to avoid looking stuck during APT/PHP/PostgreSQL',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.137',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`install.sh`: si `add-apt-repository ppa:ondrej/php` se queda colgado o falla por timeout de Launchpad, aplica fallback directo con keyring y `https://ppa.launchpadcontent.net/ondrej/php/ubuntu`',
                            '`install.sh`: `add-apt-repository` queda limitado con `timeout 90` para no bloquear indefinidamente instalaciones virgenes',
                        ],
                        'en' => [
                            '`install.sh`: if `add-apt-repository ppa:ondrej/php` hangs or fails due to Launchpad timeout, it falls back to a direct keyring plus `https://ppa.launchpadcontent.net/ondrej/php/ubuntu` source',
                            '`install.sh`: `add-apt-repository` is capped with `timeout 90` to avoid indefinitely blocking fresh installs',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.136',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`install.sh`: el paso PHP ya no muere silenciosamente en `add-apt-repository`, `apt-get update`, `apt-get install` o `php-fpm`; muestra las ultimas lineas del log real',
                            '`install.sh`: nuevo log temporal `/tmp/musedock-panel-install-php.log` para diagnosticar fallos de repositorio PHP/PPA/Sury en servidores virgenes',
                            '`install.sh`: trap global para errores no controlados, mostrando linea y ultimas lineas de `/tmp/musedock-panel-install.log`',
                        ],
                        'en' => [
                            '`install.sh`: the PHP step no longer dies silently on `add-apt-repository`, `apt-get update`, `apt-get install`, or `php-fpm`; it shows the latest real log lines',
                            '`install.sh`: new temporary log `/tmp/musedock-panel-install-php.log` to diagnose PHP/PPA/Sury repository failures on fresh servers',
                            '`install.sh`: global trap for unhandled errors, showing the line and latest `/tmp/musedock-panel-install.log` lines',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.135',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            'Setup inicial `/setup`: textos auxiliares y notas de firewall/TLS pasan a colores claros sobre fondo azul oscuro para evitar gris sobre azul poco legible',
                            'Setup inicial: codigos como `ALLOWED_IPS`, puertos y ayudas de IP/CIDR quedan con contraste alto',
                        ],
                        'en' => [
                            'Initial setup `/setup`: helper texts and firewall/TLS notes now use light colors on the dark blue background to avoid low-contrast grey-on-blue text',
                            'Initial setup: code snippets such as `ALLOWED_IPS`, ports, and IP/CIDR hints now have high contrast',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.134',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'docs' => [
                        'es' => [
                            'Nueva seccion padre `/docs/bugs-sections` para articulos de incidencias reales: sintomas, diagnostico, causa raiz, fix y prevencion',
                            'Nuevo articulo `/docs/bugs/err-ssl-protocol-error` documentando el bug de `ERR_SSL_PROTOCOL_ERROR` por IP/dominio en `8444`, Caddy/PHP, `wrong version number`, runtime API y Caddyfile',
                            '`/docs`: nueva card padre "Bugs: incidencias y diagnostico"; la busqueda indexa tambien los articulos de Bugs',
                        ],
                        'en' => [
                            'New parent section `/docs/bugs-sections` for real incident articles: symptoms, diagnosis, root cause, fix, and prevention',
                            'New article `/docs/bugs/err-ssl-protocol-error` documenting the `ERR_SSL_PROTOCOL_ERROR` bug by IP/domain on `8444`, Caddy/PHP, `wrong version number`, runtime API, and Caddyfile',
                            '`/docs`: new parent card "Bugs: incidencias y diagnostico"; search also indexes Bug articles',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.133',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`bin/update.sh` e `install.sh`: corregida la extraccion del bloque Caddy del panel para eliminar el bloque `:PANEL_PORT` completo, incluyendo cierres anidados de `reverse_proxy`',
                            'Evita que quede una llave `}` suelta en `/etc/caddy/Caddyfile`, que provocaba `subject does not qualify for certificate: \'}\'` y dejaba `8444` sin TLS funcional',
                        ],
                        'en' => [
                            '`bin/update.sh` and `install.sh`: fixed panel Caddy block extraction so the full `:PANEL_PORT` block is removed, including nested `reverse_proxy` closing braces',
                            'Prevents a dangling `}` in `/etc/caddy/Caddyfile`, which caused `subject does not qualify for certificate: \'}\'` and left `8444` without working TLS',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.132',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Caddy TLS por IP: retirado `default_sni` para compatibilidad con builds de Caddy que no lo validan',
                            '`bin/update.sh`: la reparacion TLS del panel se ejecuta al final, despues de cualquier reparacion runtime por API, y elimina `--resume` para arrancar desde Caddyfile',
                            '`cluster-worker.php` y `repair-caddy-routes.php`: si `PANEL_PORT` ya esta gestionado por Caddyfile con `tls internal`, no mutan el runtime del panel por API y evitan degradar `8444` a HTTP plano',
                        ],
                        'en' => [
                            'Caddy IP TLS: removed `default_sni` for compatibility with Caddy builds that do not validate it',
                            '`bin/update.sh`: panel TLS repair now runs last, after any runtime API repair, and removes `--resume` so Caddy starts from the Caddyfile',
                            '`cluster-worker.php` and `repair-caddy-routes.php`: when `PANEL_PORT` is already managed by the Caddyfile with `tls internal`, they skip panel runtime API mutation and avoid degrading `8444` to plain HTTP',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.131',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'TLS por IP en instalaciones nuevas: Caddy declara explicitamente `https://IP:PANEL_PORT`, `https://127.0.0.1:PANEL_PORT`, `https://localhost:PANEL_PORT` y `default_sni`, evitando `tlsv1 alert internal error`',
                            '`bin/update.sh`: repara automaticamente el bloque TLS del panel en Caddy al actualizar, preservando otros bloques no-panel del Caddyfile',
                        ],
                        'en' => [
                            'IP-based TLS on new installs: Caddy now explicitly declares `https://IP:PANEL_PORT`, `https://127.0.0.1:PANEL_PORT`, `https://localhost:PANEL_PORT`, and `default_sni`, avoiding `tlsv1 alert internal error`',
                            '`bin/update.sh`: automatically repairs the panel TLS block in Caddy during updates, preserving other non-panel Caddyfile blocks',
                        ],
                    ],
                    'notes' => [
                        'es' => [
                            'El puerto publico sigue siendo Caddy/TLS (`8444`) y el PHP interno queda solo en `127.0.0.1:8445`',
                        ],
                        'en' => [
                            'The public port remains Caddy/TLS (`8444`) and internal PHP stays bound only to `127.0.0.1:8445`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.130',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`install.sh`: el puerto publico del panel (`8444`) queda reservado para Caddy/TLS; ya no cae a PHP HTTP directo en `0.0.0.0:8444` si Caddy falla',
                            '`install.sh`: Caddyfile del panel usa `:PANEL_PORT` con `tls internal`, valido para acceso por IP/host con certificado interno',
                            'Health check: ya no considera correcto HTTP plano en `PANEL_PORT`; detecta y avisa del caso que provoca `ERR_SSL_PROTOCOL_ERROR`',
                        ],
                        'en' => [
                            '`install.sh`: the public panel port (`8444`) is reserved for Caddy/TLS; it no longer falls back to direct PHP HTTP on `0.0.0.0:8444` when Caddy fails',
                            '`install.sh`: panel Caddyfile uses `:PANEL_PORT` with `tls internal`, valid for IP/host access with an internal certificate',
                            'Health check: plain HTTP on `PANEL_PORT` is no longer accepted as healthy; it detects and reports the case that causes `ERR_SSL_PROTOCOL_ERROR`',
                        ],
                    ],
                    'notes' => [
                        'es' => [
                            '`ERR_SSL_PROTOCOL_ERROR` no es un aviso de certificado: significa que el navegador intenta HTTPS pero el puerto responde HTTP plano, por eso no aparece la opcion normal de "avanzado"',
                        ],
                        'en' => [
                            '`ERR_SSL_PROTOCOL_ERROR` is not a certificate warning: it means the browser tries HTTPS but the port answers plain HTTP, so the normal "advanced" certificate option is not shown',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.129',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'SweetAlert global: corregida recursion infinita en `window.Swal.fire` que provocaba `Maximum call stack size exceeded` y bloqueaba botones como `/settings/updates`',
                        ],
                        'en' => [
                            'Global SweetAlert: fixed infinite recursion in `window.Swal.fire` causing `Maximum call stack size exceeded` and blocking buttons such as `/settings/updates`',
                        ],
                    ],
                    'docs' => [
                        'es' => [
                            '`/docs/install-recovery`: comandos de primera instalacion separados para usuario `root` y usuario con `sudo`, evitando el bloque confuso con `sudo -i`',
                            '`/docs/install-recovery`: nota de diagnostico si `install.sh` no muestra salida, usando `sudo bash -x install.sh`',
                        ],
                        'en' => [
                            '`/docs/install-recovery`: first-install commands split for `root` and sudo users, avoiding the confusing `sudo -i` block',
                            '`/docs/install-recovery`: diagnostic note when `install.sh` shows no output, using `sudo bash -x install.sh`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.128',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'docs' => [
                        'es' => [
                            'Nueva guia especial `/docs/install-recovery` con primera instalacion desde GitHub, carpeta correcta (`/opt/musedock-panel`), comandos de instalacion y primer acceso web',
                            'Documentadas las opciones principales de `install.sh`: puerto, PHP, PostgreSQL interno, MySQL opcional, firewall, IP/CIDR permitido y Fail2Ban',
                            'Documentado como actualizar desde shell con `bin/update.sh --auto`',
                            'Documentada recuperacion PostgreSQL/.env: diferencia entre superusuario `postgres`, usuario DB `musedock_panel`, `DB_PASS` y admin web del panel',
                        ],
                        'en' => [
                            'New special guide `/docs/install-recovery` covering first install from GitHub, correct directory (`/opt/musedock-panel`), install commands, and first web access',
                            'Documented the main `install.sh` options: port, PHP, internal PostgreSQL, optional MySQL, firewall, allowed IP/CIDR, and Fail2Ban',
                            'Documented shell update with `bin/update.sh --auto`',
                            'Documented PostgreSQL/.env recovery: difference between `postgres` superuser, `musedock_panel` DB user, `DB_PASS`, and panel web admin',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.127',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`install.sh`: en servidores virgenes/minimos ya no depende de `sudo` para ejecutar comandos como usuario `postgres`; usa `runuser -u postgres -- ...`',
                            'Instalador PostgreSQL: evita que un servidor limpio sin `sudo` parezca necesitar credenciales manuales del superusuario `postgres`',
                        ],
                        'en' => [
                            '`install.sh`: fresh/minimal servers no longer require `sudo` to run commands as `postgres`; it uses `runuser -u postgres -- ...`',
                            'PostgreSQL installer: prevents a clean server without `sudo` from looking like it needs manual `postgres` superuser credentials',
                        ],
                    ],
                    'notes' => [
                        'es' => [
                            'El usuario de base de datos del panel (`musedock_panel`) y su password los crea el instalador shell y los escribe en `.env`; el setup web solo crea el primer admin del panel',
                        ],
                        'en' => [
                            'The panel database user (`musedock_panel`) and password are created by the shell installer and written to `.env`; the web setup only creates the first panel admin',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.126',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`install.sh`: deteccion de firewall mas segura y explicita: distingue UFW activo, UFW instalado pero inactivo, iptables restrictivo, iptables instalado sin politica restrictiva y ausencia de firewall',
                            '`install.sh`: si iptables ya esta activo/restrictivo, se respeta iptables aunque UFW este instalado pero inactivo; no se activa UFW por sorpresa',
                            '`install.sh`: la restriccion del puerto del panel permite introducir IP o rango CIDR para abrir `PANEL_PORT`/`8444` solo a fuentes de confianza y guardar `ALLOWED_IPS`',
                            '`install.sh`: Fail2Ban ya no se toca automaticamente sin confirmacion; si esta instalado pregunta si sincronizar jails MuseDock, y si no esta instalado pregunta si instalarlo',
                        ],
                        'en' => [
                            '`install.sh`: safer and explicit firewall detection: active UFW, installed inactive UFW, restrictive iptables, installed non-restrictive iptables, and no firewall are handled separately',
                            '`install.sh`: if iptables is already active/restrictive, iptables is respected even when UFW is installed but inactive; UFW is not activated unexpectedly',
                            '`install.sh`: panel-port restriction accepts an IP or CIDR range to open `PANEL_PORT`/`8444` only to trusted sources and persist `ALLOWED_IPS`',
                            '`install.sh`: Fail2Ban is no longer touched automatically without confirmation; if installed it asks before syncing MuseDock jails, and if missing it asks before installing',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Instalador: opcion real para saltar firewall/Fail2Ban sin instalar ni modificar servicios existentes',
                        ],
                        'en' => [
                            'Installer: real option to skip firewall/Fail2Ban without installing or modifying existing services',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.125',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Cron `musedock-backup`: corregido el backup horario de la BD del panel cuando `storage/backups` no existe o no es escribible por `postgres`',
                            '`update.sh`: ahora normaliza `/etc/cron.d/musedock-backup`, crea `storage/backups` como `postgres:www-data` con modo `0770` y evita el error `cannot create ... Permission denied`',
                            '`install.sh`: todas las rutas de instalacion/reparacion escriben el cron seguro, ejecutando `pg_dump` como `postgres` pero dejando la creacion/redireccion del archivo bajo `root`',
                        ],
                        'en' => [
                            '`musedock-backup` cron: fixed hourly panel DB backup when `storage/backups` does not exist or is not writable by `postgres`',
                            '`update.sh`: now normalizes `/etc/cron.d/musedock-backup`, creates `storage/backups` as `postgres:www-data` with mode `0770`, and avoids the `cannot create ... Permission denied` error',
                            '`install.sh`: all install/repair paths write the safe cron, running `pg_dump` as `postgres` while keeping file creation/redirection under `root`',
                        ],
                    ],
                    'notes' => [
                        'es' => [
                            'El backup lo lanza cron, no el proceso web del panel. Aunque el panel corra como root, la linea antigua fallaba porque el shell intentaba crear el `.sql.gz` como usuario `postgres`',
                        ],
                        'en' => [
                            'The backup is launched by cron, not the panel web process. Even if the panel runs as root, the old line failed because the shell tried to create the `.sql.gz` as `postgres`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.124',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`/settings/updates`: el boton `Actualizar` ya no oculta errores del backend; si no puede arrancar el updater muestra el mensaje real en modal y en la salida de progreso',
                            '`/settings/updates`: si la peticion se corta por reinicio del panel, la UI sigue haciendo polling y recarga automaticamente cuando el panel vuelve',
                        ],
                        'en' => [
                            '`/settings/updates`: the `Update` button no longer hides backend errors; if the updater cannot start, the real message is shown in a modal and in the progress output',
                            '`/settings/updates`: if the request is interrupted by the panel restart, the UI keeps polling and reloads automatically when the panel is back',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            '`/settings/updates`: spinners y bloqueo visual en `Comprobar ahora` y `Actualizar` para evitar dobles clicks y dejar claro que la pagina esta trabajando',
                        ],
                        'en' => [
                            '`/settings/updates`: spinners and disabled states on `Check now` and `Update` to prevent double clicks and make page activity explicit',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.123',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/mail?tab=queue`: historico relay mas compacto, con detalle truncado para evitar scroll horizontal y boton de ojo para abrir modal con evento completo',
                            'Historico relay: el parser correlaciona lineas de Postfix por queue id para rellenar `from` y dominio cuando la linea `status=sent/deferred/bounced` solo trae `to`',
                            'Al reingestar `mail.log`, eventos ya guardados en BD actualizan campos vacios (`from`, dominio, relay, dsn, detalle) si el log permite completarlos',
                        ],
                        'en' => [
                            '`/mail?tab=queue`: more compact relay history, with truncated details to avoid horizontal scroll and an eye button to open the full event modal',
                            'Relay history: parser correlates Postfix lines by queue id to fill `from` and domain when the `status=sent/deferred/bounced` line only carries `to`',
                            'When re-ingesting `mail.log`, already stored DB events fill empty fields (`from`, domain, relay, dsn, detail) when the log provides them',
                        ],
                    ],
                    'docs' => [
                        'es' => [
                            '`/docs/mail/relay`: nueva seccion Laravel/SaaS con `MAIL_LOCAL_URL`, DSN SMTP interno, `verify_peer=0`, mailer `local` y `failover` local + proveedor backup',
                            '`/docs/mail/queue`: documentado como se alimenta el historico desde `mail.log`/`maillog`, correlacion por queue id y modal de detalle raw',
                        ],
                        'en' => [
                            '`/docs/mail/relay`: new Laravel/SaaS section with `MAIL_LOCAL_URL`, internal SMTP DSN, `verify_peer=0`, `local` mailer, and local + backup-provider `failover`',
                            '`/docs/mail/queue`: documented how history is fed from `mail.log`/`maillog`, queue-id correlation, and raw-detail modal',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.122',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            '`/mail?tab=relay`: edicion de usuarios SMTP del relay desde la tabla, con descripcion, limite/hora, dominios remitentes permitidos y cambio de password',
                            'Relay SMTP: opcion de mantener password, generar una nueva o definir una manual; si cambia, se actualiza el usuario SASL real en `sasldb2` y se guarda cifrada para migraciones',
                        ],
                        'en' => [
                            '`/mail?tab=relay`: relay SMTP users can now be edited from the table, including description, hourly limit, allowed sender domains, and password changes',
                            'SMTP Relay: keep password, generate a new one, or set a custom one; password changes update the real SASL user in `sasldb2` and are stored encrypted for migrations',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            '`/mail?tab=relay`: spinner al crear usuario SMTP y al guardar/borrar usuarios',
                            'Edicion y borrado de usuarios SMTP requieren modal de confirmacion y password admin antes de tocar credenciales sensibles',
                        ],
                        'en' => [
                            '`/mail?tab=relay`: spinner feedback when creating SMTP users and when saving/deleting users',
                            'Editing and deleting SMTP users requires confirmation modal plus admin password before touching sensitive credentials',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.121',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'docs' => [
                        'es' => [
                            'Nueva guia `/docs/mail/hostname` explicando dominio raiz vs `mail.dominio.com` como hostname de correo',
                            'La guia cubre Solo Envio, Relay Privado, Correo Completo, DNS A/TXT/MX, PTR/rDNS, Cloudflare `Solo DNS`, certificados TLS y pasos de cambio desde Infra',
                            '`/docs/mail-sections` y `/docs/mail/infra` enlazan la nueva guia para que aparezca en el mapa Mail y en busqueda',
                        ],
                        'en' => [
                            'New `/docs/mail/hostname` guide explaining root domain vs `mail.domain.com` as mail hostname',
                            'The guide covers Send Only, Private Relay, Full Mail, DNS A/TXT/MX, PTR/rDNS, Cloudflare `DNS only`, TLS certificates, and change steps from Infra',
                            '`/docs/mail-sections` and `/docs/mail/infra` link the new guide so it appears in the Mail map and search',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.120',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'SweetAlert global: cualquier llamada directa a `Swal.fire()` usa ahora el tema oscuro del panel por defecto',
                            'Modales: corregido contraste de texto en todos los modales, incluyendo confirmaciones de eliminar dominio relay, reparacion DKIM, loaders y resultados',
                            'Modales con fondo claro explicito reciben fallback de texto oscuro para evitar titulos grises/blancos ilegibles',
                        ],
                        'en' => [
                            'Global SweetAlert: direct `Swal.fire()` calls now use the panel dark theme by default',
                            'Modals: fixed text contrast across all modals, including relay-domain delete confirmations, DKIM repair, loaders, and results',
                            'Explicit light-background modals now get a dark-text fallback to avoid unreadable gray/white titles',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.119',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`/mail?tab=general`: corregido el icono vacio de la card `Dominios relay activos` usando un icono compatible con Bootstrap Icons',
                            'SweetAlert: `SwalDark` queda expuesto globalmente para que los modales de Mail usen tema oscuro real y textos legibles',
                            'Modales: contraste reforzado para titulos y contenido en tema oscuro, con fallback legible si algun modal usa fondo claro',
                        ],
                        'en' => [
                            '`/mail?tab=general`: fixed the empty icon on the `Active relay domains` card by using a Bootstrap Icons-compatible icon',
                            'SweetAlert: `SwalDark` is now exposed globally so Mail modals use the real dark theme with readable text',
                            'Modals: stronger contrast for titles and content in dark theme, with readable fallback for light-background modals',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.118',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/mail?tab=relay`: los botones de verificacion DNS muestran spinner y quedan deshabilitados mientras se ejecuta la comprobacion',
                            'Relay: el refresco global `Refrescar DNS + BD` y el refresco individual `Revisar DNS` tienen feedback visual inmediato para evitar dobles envios',
                        ],
                        'en' => [
                            '`/mail?tab=relay`: DNS verification buttons now show a spinner and remain disabled while checks run',
                            'Relay: global `Refresh DNS + DB` and per-domain `Check DNS` actions now provide immediate visual feedback to avoid duplicate submissions',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.117',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Relay: nuevo historico persistente en BD (`mail_relay_events`) para eventos Postfix `sent`, `deferred` y `bounced` parseados desde `mail.log`/`maillog`',
                        ],
                        'en' => [
                            'Relay: new persistent DB history (`mail_relay_events`) for Postfix `sent`, `deferred`, and `bounced` events parsed from `mail.log`/`maillog`',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            '`/mail?tab=queue`: el historico reciente del relay ahora lee desde BD, no directamente desde el archivo de log',
                            '`Vaciar mail.log`: antes de truncar `mail.log`/`maillog`, el panel archiva los eventos detectados en BD y conserva el historico',
                            'Las metricas de General (`emails enviados`, diferidos y rebotes) usan el historico persistente en BD',
                        ],
                        'en' => [
                            '`/mail?tab=queue`: recent relay history now reads from DB, not directly from the log file',
                            '`Clear mail.log`: before truncating `mail.log`/`maillog`, the panel archives detected events into DB and keeps history',
                            'General metrics (`sent mail`, deferred, and bounced) now use persistent DB history',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Borrar o rotar `mail.log` ya no hace desaparecer el historico del relay mostrado por el panel',
                        ],
                        'en' => [
                            'Deleting or rotating `mail.log` no longer removes relay history shown by the panel',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.116',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            'Sidebar: el enlace `Mail` apunta siempre a `/mail?tab=general` y `/mail` redirige a esa URL',
                            '`/mail?tab=general`: se elimina el bloque duplicado de General y se consolidan las cards de resumen',
                            '`/mail?tab=general`: cards dinamicas segun modo (`Relay Privado`, `Solo Envio`, `Correo Completo`, `SMTP Externo`)',
                            'Relay Privado muestra emails enviados, dominios relay activos, usuarios SMTP habilitados y cola actual',
                            'Las metricas de envio se leen de forma acotada desde `mail.log`/`maillog` para reflejar actividad real reciente',
                        ],
                        'en' => [
                            'Sidebar: `Mail` now always points to `/mail?tab=general`, and `/mail` redirects there',
                            '`/mail?tab=general`: duplicate General block removed and summary cards consolidated',
                            '`/mail?tab=general`: dynamic cards based on mail mode (`Private Relay`, `Send Only`, `Full Mail`, `External SMTP`)',
                            'Private Relay shows sent mail, active relay domains, enabled SMTP users, and current queue',
                            'Delivery metrics are read from bounded `mail.log`/`maillog` scans to reflect recent real activity',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.115',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            '`/mail?tab=deliverability`: nuevo canal `Relay autenticado (SASL/STARTTLS)` para probar credenciales reales creadas en `Usuarios SMTP del relay`',
                        ],
                        'en' => [
                            '`/mail?tab=deliverability`: new `Authenticated relay (SASL/STARTTLS)` channel to test real credentials created under relay SMTP users',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'El test autenticado del relay usa flujo de SaaS remoto: STARTTLS, AUTH LOGIN/SASL, `MAIL FROM` con el remitente elegido y mensaje `texto + HTML`',
                            'Health repair cron: el template de `musedock-backup` prepara `storage/backups` para `postgres:www-data` y evita errores de permisos en redireccion',
                        ],
                        'en' => [
                            'Authenticated relay test uses the same remote SaaS flow: STARTTLS, AUTH LOGIN/SASL, selected `MAIL FROM`, and `text + HTML` message',
                            'Health repair cron: `musedock-backup` template now prepares `storage/backups` for `postgres:www-data` and avoids redirect permission errors',
                        ],
                    ],
                    'notes' => [
                        'es' => [
                            'La password del relay no se re-muestra por seguridad; para probar credenciales hay que introducir la password generada al crear el usuario SMTP',
                        ],
                        'en' => [
                            'Relay passwords are not re-displayed for security; credential tests require entering the password generated when the SMTP user was created',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.114',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/mail?tab=deliverability` > `Test de envio`: se anaden cabeceras `List-ID` y `List-Unsubscribe` para mejorar validacion externa tipo Mail-Tester',
                            '`/mail?tab=deliverability`: texto de ayuda aclarando que Mail-Tester llama "autenticado" a SPF/DKIM/DMARC; SMTP AUTH requiere usuario/password y no sustituye DKIM',
                        ],
                        'en' => [
                            '`/mail?tab=deliverability` > `Send test`: added `List-ID` and `List-Unsubscribe` headers to improve external Mail-Tester-style validation',
                            '`/mail?tab=deliverability`: help text now clarifies that Mail-Tester means SPF/DKIM/DMARC by "authenticated"; SMTP AUTH requires username/password and does not replace DKIM',
                        ],
                    ],
                    'notes' => [
                        'es' => [
                            'SMTP autenticado valida la conexion, pero la firma DKIM depende de OpenDKIM/Postfix y de los milters/configuracion del dominio remitente',
                        ],
                        'en' => [
                            'Authenticated SMTP validates the connection, but DKIM signing depends on OpenDKIM/Postfix and the sender domain milter/configuration',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.113',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/mail?tab=deliverability`: ahora persiste el ultimo resultado DNS completo (incluyendo `A`, `PTR/rDNS` y `blacklists`) para no volver a `N/D` al recargar',
                            '`/mail?tab=deliverability`: validacion PTR mas robusta, aceptando alias/fcRDNS validos cuando resuelven a la misma IP del hostname esperado',
                            '`/mail?tab=deliverability` > `Test de envio`: el correo de prueba pasa a formato real `multipart` (`texto + HTML`)',
                            '`/mail?tab=deliverability` > `Test de envio`: nuevo selector de canal (`Auto`, `Local`, `SMTP autenticado`); `Auto` usa SMTP autenticado en modo externo y flujo local en modos con Postfix local',
                        ],
                        'en' => [
                            '`/mail?tab=deliverability`: now persists full last DNS results (including `A`, `PTR/rDNS`, and `blacklists`) so rows no longer fall back to `N/A` after reload',
                            '`/mail?tab=deliverability`: stronger PTR validation now accepts valid alias/fcRDNS cases when they resolve to the same IP as expected hostname',
                            '`/mail?tab=deliverability` > `Send test`: test email now uses real `multipart` format (`text + HTML`)',
                            '`/mail?tab=deliverability` > `Send test`: new transport selector (`Auto`, `Local`, `Authenticated SMTP`); `Auto` uses authenticated SMTP in external mode and local Postfix flow otherwise',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Corregidos falsos positivos de `PTR/rDNS = Revisar` cuando el PTR era valido pero no coincidia literalmente con el hostname configurado',
                            'En modo diferido de entregabilidad, `A/PTR/blacklists` ya no se pierden al refrescar la pagina',
                        ],
                        'en' => [
                            'Fixed false-positive `PTR/rDNS = Review` cases when PTR was valid but not an exact literal match to configured hostname',
                            'In deferred deliverability mode, `A/PTR/blacklists` no longer disappear after page reload',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.112',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/mail?tab=deliverability`: bloque de test externo de reputacion con enlace a Mail-Tester y notas de validacion (SPF/DKIM/DMARC/rDNS)',
                            '`/mail?tab=deliverability`: test de envio con selector de remitente (`Recomendado`, `mail_from_address`, `Email admin`) y `Return-Path` forzado para SPF/DMARC',
                            '`/mail?tab=deliverability`: aviso contextual cuando `non_smtpd_milters` no incluye OpenDKIM',
                            '`/mail` (General): nueva card de mantenimiento `Normalizar DKIM` visible incluso en estado estable',
                            'Reparador local de mail: normaliza `smtpd_milters` y `non_smtpd_milters` asegurando OpenDKIM sin eliminar otros milters',
                        ],
                        'en' => [
                            '`/mail?tab=deliverability`: external reputation test block with Mail-Tester link and SPF/DKIM/DMARC/rDNS validation notes',
                            '`/mail?tab=deliverability`: send-test form now includes sender source selector (`Recommended`, `mail_from_address`, `Admin email`) and forced `Return-Path` for realistic SPF/DMARC tests',
                            '`/mail?tab=deliverability`: contextual warning when `non_smtpd_milters` does not include OpenDKIM',
                            '`/mail` (General): new always-visible `Normalize DKIM` maintenance card, even when system is stable',
                            'Local mail repair now normalizes both `smtpd_milters` and `non_smtpd_milters`, ensuring OpenDKIM without removing other existing milters',
                        ],
                    ],
                    'security' => [
                        'es' => [
                            '`/mail/repair-local`: bloqueo defensivo cuando no existe huella local de mail (`repair_available=false`)',
                            'Modal de reparacion con texto explicito: no sobrescribe dominios, cuentas, buzones, aliases, cola ni DNS',
                        ],
                        'en' => [
                            '`/mail/repair-local`: defensive block when no local mail footprint exists (`repair_available=false`)',
                            'Repair modal now explicitly states it does not overwrite domains, accounts, mailboxes, aliases, queue, or DNS',
                        ],
                    ],
                    'docs' => [
                        'es' => [
                            '`/docs/mail/deliverability`: guia ampliada con arquitectura hibrida multi-proveedor y tabla tipo Cloudflare',
                            '`/docs/mail/deliverability`: recomendaciones operativas para `dmarc@`, `postgresql@`, `root@`',
                            '`/docs/mail/relay` y `/docs/mail/webmail`: secciones ampliadas de comportamiento y autenticacion',
                        ],
                        'en' => [
                            '`/docs/mail/deliverability`: expanded guide with hybrid multi-provider architecture and Cloudflare-like table',
                            '`/docs/mail/deliverability`: operational mailbox suggestions for `dmarc@`, `postgresql@`, `root@`',
                            '`/docs/mail/relay` and `/docs/mail/webmail`: expanded behavior and authentication sections',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.111',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/mail?tab=deliverability`: tras `Comprobar DNS ahora`, la vista muestra checks en caliente de `A hostname`, `PTR/rDNS` y `blacklists`',
                            '`/mail?tab=deliverability`: tabla de `Registros recomendados` adaptada a campos reales de Cloudflare (`Tipo`, `Nombre`, `Contenido`, `Prioridad`, `Proxy`, `TTL`, `Donde`)',
                            '`/mail?tab=deliverability`: normalizacion de `Host` para raiz (`@`) y subdominios',
                        ],
                        'en' => [
                            '`/mail?tab=deliverability`: after `Check DNS now`, view now includes live checks for `A hostname`, `PTR/rDNS`, and `blacklists`',
                            '`/mail?tab=deliverability`: `Recommended records` table adapted to real Cloudflare fields (`Type`, `Host`, `Value`, `Priority`, `Proxy`, `TTL`, `Where`)',
                            '`/mail?tab=deliverability`: host normalization for root (`@`) and subdomains',
                        ],
                    ],
                    'docs' => [
                        'es' => [
                            '`/docs/mail/deliverability`: notas para coexistencia con otros proveedores SMTP/relay (SPF combinado, DKIM por selector y DMARC unico)',
                        ],
                        'en' => [
                            '`/docs/mail/deliverability`: coexistence notes for additional SMTP/relay providers (combined SPF, selector-based DKIM, single DMARC)',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.110',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Docs Mail: nueva guia padre `/docs/mail-sections` y guias hijas `/docs/mail/{slug}` (`general`, `domains`, `webmail`, `relay`, `queue`, `migration`, `infra`, `deliverability`)',
                        ],
                        'en' => [
                            'Mail Docs: new parent guide `/docs/mail-sections` and child guides under `/docs/mail/{slug}` (`general`, `domains`, `webmail`, `relay`, `queue`, `migration`, `infra`, `deliverability`)',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            '`/docs`: la home incorpora Mail como guia padre y la busqueda indexa tambien metadatos/contenido de guias hijas',
                            '`/mail?tab=deliverability`: checks DNS pasan a modo on-demand (no se ejecutan automaticamente al entrar en `/mail`)',
                            'En modo relay, `Comprobar DNS ahora` sincroniza DNS y estado BD (`active/pending`) en una sola accion',
                            'Sin check on-demand, la vista usa estado diferido guardado en BD (`spf_verified`, `dkim_verified`, `dmarc_verified`)',
                        ],
                        'en' => [
                            '`/docs`: home now includes Mail parent guide and search indexes child-guide metadata/content',
                            '`/mail?tab=deliverability`: DNS checks are now on-demand only (no automatic check on `/mail` load)',
                            'In relay mode, `Check DNS now` syncs DNS and DB status (`active/pending`) in one action',
                            'Without on-demand check, view uses deferred DB status (`spf_verified`, `dkim_verified`, `dmarc_verified`)',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            '`/docs`: corregido icono roto en la card padre de Mail',
                        ],
                        'en' => [
                            '`/docs`: fixed broken icon on Mail parent card',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.109',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/mail` (tabs Relay, Queue, Webmail, Migracion e Infra): se reemplazan confirmaciones nativas (`confirm/alert/prompt`) por modales SweetAlert2 para una UX consistente',
                            '`/mail?tab=relay` y `/mail?tab=deliverability`: accion unificada `Refrescar DNS + BD` (sin botones redundantes por fila) con feedback mas claro de dominios pendientes',
                            '`/mail?tab=infra&setup=1`: cuando ya hay configuracion, el estado inicial aparece como `Configurado` y el CTA pasa a `Actualizar ...` segun el modo en lugar de `Instalar ...`',
                            '`/mail?tab=infra&setup=1`: nuevos avisos de coherencia entre hostname de mail, DNS (A/MX/PTR) y parametros de Webmail',
                        ],
                        'en' => [
                            '`/mail` (Relay, Queue, Webmail, Migration and Infra tabs): native browser confirmations (`confirm/alert/prompt`) are replaced with SweetAlert2 dialogs for consistent UX',
                            '`/mail?tab=relay` and `/mail?tab=deliverability`: unified `Refresh DNS + DB` action (no redundant per-row buttons) with clearer feedback for pending domains',
                            '`/mail?tab=infra&setup=1`: when mail is already configured, initial status shows `Configured` and CTA switches to `Update ...` per mode instead of `Install ...`',
                            '`/mail?tab=infra&setup=1`: new consistency hints between mail hostname, DNS (A/MX/PTR) and Webmail parameters',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Relay deliverability: la validacion DKIM ahora usa el selector real del dominio (no solo `default` fijo), evitando falsos `pending` cuando el selector cambia',
                            'Checks DNS de entregabilidad: refuerzo de TXT/A/PTR combinando `dns_get_record` con consultas `dig` (resolver local + 1.1.1.1 + 8.8.8.8) para reducir resultados inconsistentes por cache/resolver local',
                            'Acciones delicadas de Relay (`borrar dominio`, `borrar usuario`, `borrar cola`, `borrar mensaje`, `borrar historico`) ahora requieren password admin tambien en backend, no solo en frontend',
                        ],
                        'en' => [
                            'Relay deliverability: DKIM validation now uses each domain real selector (instead of fixed `default`), preventing false `pending` states when selector differs',
                            'Deliverability DNS checks: TXT/A/PTR now combine `dns_get_record` with `dig` queries (local resolver + 1.1.1.1 + 8.8.8.8) to reduce inconsistent cache/local-resolver results',
                            'Sensitive Relay actions (`delete domain`, `delete user`, `delete queue`, `delete message`, `clear history`) now require admin password on backend too, not just frontend',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.108',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            '`/mail?tab=infra&setup=1`: el instalador de mail ahora precarga la configuracion actual (modo, destino local/remoto, hostname, relay/WireGuard/SMTP) y muestra un resumen de "modo actual configurado"',
                            '`/mail?tab=relay` y `/mail?tab=deliverability`: nuevo refresco masivo de dominios relay para sincronizar estado DNS en BD (`active/pending`) desde un solo boton',
                        ],
                        'en' => [
                            '`/mail?tab=infra&setup=1`: mail setup now preloads current configuration (mode, local/remote target, hostname, relay/WireGuard/SMTP) and shows a "current configured mode" summary',
                            '`/mail?tab=relay` and `/mail?tab=deliverability`: new bulk relay-domain refresh to sync DNS status in DB (`active/pending`) from a single button',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            '`/mail?tab=webmail`: la configuracion queda plegable cuando ya esta configurada, mostrando resumen actual de proveedor/host/IMAP/SMTP',
                            '`/mail?tab=webmail`: edicion protegida por candado con bloqueo por defecto; los parametros IMAP/SMTP gestionados por el modo de correo quedan bloqueados en duro con aviso para evitar romper la configuracion',
                            '`/mail?tab=webmail`: los inputs solo se autocompletan con defaults cuando hay backend de mail capaz de proveerlos; si no, quedan vacios (sin placeholders forzados)',
                            '`/mail?tab=webmail`: reorganizacion visual para dejar cada boton de accion debajo de su bloque funcional (instalacion, hostnames extra, sieve)',
                            '`/mail?tab=queue`: todas las acciones destructivas y de mantenimiento de cola/historico usan confirmaciones SweetAlert2 en lugar de `confirm()` nativo',
                        ],
                        'en' => [
                            '`/mail?tab=webmail`: config is now collapsible when already configured, with a live summary of provider/host/IMAP/SMTP',
                            '`/mail?tab=webmail`: lock-based protected editing with default locked state; IMAP/SMTP params managed by current mail mode are hard-locked with guidance to avoid breaking config',
                            '`/mail?tab=webmail`: inputs only auto-fill defaults when a mail backend can provide them; otherwise they stay blank (no forced placeholders)',
                            '`/mail?tab=webmail`: visual reorganization so each action button sits below its functional section (install, extra hostnames, sieve)',
                            '`/mail?tab=queue`: destructive and maintenance queue/log actions now use SweetAlert2 confirmations instead of native `confirm()`',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            '`/mail`: al refrescar un dominio relay se conserva la pestana de origen (`relay` o `deliverability`) y no se fuerza volver siempre a `relay`',
                        ],
                        'en' => [
                            '`/mail`: refreshing one relay domain now preserves the source tab (`relay` or `deliverability`) instead of always forcing a redirect to `relay`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.107',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Docs Settings: nueva estructura de guias padre/hijas con rutas dedicadas (`/docs/settings-sections`, `/docs/settings/{slug}`), incluyendo guias base de Cluster, Federation y replica espejo PostgreSQL master/slave',
                            '`/docs/settings/{slug}`: boton real de estrella para anadir/quitar una guia en "Accesos directos especiales", guardado de forma persistente en configuracion del panel',
                            '`/mail?tab=queue`: nuevo boton para vaciar el historico del relay (`mail.log`/`maillog`) con confirmacion previa',
                        ],
                        'en' => [
                            'Settings Docs: new parent/child guide structure with dedicated routes (`/docs/settings-sections`, `/docs/settings/{slug}`), including baseline guides for Cluster, Federation and PostgreSQL master/slave mirror replication',
                            '`/docs/settings/{slug}`: real star button to add/remove a guide from "Special shortcuts", persisted in panel settings',
                            '`/mail?tab=queue`: new button to clear relay history (`mail.log`/`maillog`) with confirmation',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            '`/docs`: la busqueda ahora indexa tambien contenido interno de las paginas, no solo titulos/descripciones',
                            '`/docs`: home reorganizada para mostrar guias padre, accesos directos especiales y guias especiales, con iconos mas consistentes visualmente',
                            '`/mail?tab=queue`: selector de paginado del historico relay (`25/100/200/500/1000`) y conservacion del estado de pagina/tamano tras acciones de cola',
                            'Header del panel: hora del sistema en tiempo real con dia de la semana y segundos, sincronizada con zona horaria del servidor',
                            'Header del panel: reloj y boton de update/version alineados juntos a la derecha',
                            '`/docs/mail-modes`: anadido boton "Volver a Docs" junto al acceso de vuelta al instalador',
                        ],
                        'en' => [
                            '`/docs`: search now indexes internal page content as well, not only titles/descriptions',
                            '`/docs`: home reorganized to show parent guides, special shortcuts and special guides, with more visually consistent icons',
                            '`/mail?tab=queue`: relay history pagination size selector (`25/100/200/500/1000`) and preserved page/size state after queue actions',
                            'Panel header: real-time system clock with weekday and seconds, synced with server timezone',
                            'Panel header: clock and update/version badge aligned together on the right side',
                            '`/docs/mail-modes`: added a "Back to Docs" button next to the installer back action',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            '`/mail?tab=queue`: acciones de cola (reintentar/borrar) ya no resetean contexto del historico; mantienen paginacion seleccionada',
                        ],
                        'en' => [
                            '`/mail?tab=queue`: queue actions (retry/delete) no longer reset history context; selected pagination is kept',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.106',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            '`/docs`: nueva home de documentacion interna con indice de temas y busqueda simple; los enlaces globales de Docs ahora apuntan a esta home',
                        ],
                        'en' => [
                            '`/docs`: new internal documentation home with topic index and simple search; global Docs links now point to this home',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.105',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            'Docs Mail: enlace global en el footer lateral y acceso directo desde Settings para abrir `/docs/mail-modes` sin entrar primero al instalador de Mail',
                        ],
                        'en' => [
                            'Mail Docs: global link in the sidebar footer and direct access from Settings to open `/docs/mail-modes` without going through the Mail installer first',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.104',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            '`/mail?tab=queue`: nueva pestaña Cola para Relay Privado con cola real de Postfix, historico paginado y acciones para reintentar, borrar `deferred`, borrar toda la cola o borrar un mensaje concreto por Queue ID',
                        ],
                        'en' => [
                            '`/mail?tab=queue`: new Queue tab for Private Relay with the real Postfix queue, paginated history and actions to retry, delete `deferred`, delete the whole queue or delete one message by Queue ID',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'UI dark: los textos de ayuda de formularios (`form-text`) y bloques de Mail quedan forzados a colores claros para evitar texto negro sobre tarjetas oscuras',
                        ],
                        'en' => [
                            'Dark UI: form help text (`form-text`) and Mail blocks are forced to light colors to avoid black text on dark cards',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.103',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/mail?tab=relay`: los campos para crear usuarios SMTP ahora tienen labels y ayuda clara: usuario, descripcion, limite por hora, dominios remitentes permitidos y relacion con `MAIL_USERNAME`, `MAIL_PASSWORD` y `MAIL_FROM_ADDRESS`',
                        ],
                        'en' => [
                            '`/mail?tab=relay`: SMTP user creation fields now include clear labels and help: username, description, hourly limit, allowed sender domains and how they map to `MAIL_USERNAME`, `MAIL_PASSWORD` and `MAIL_FROM_ADDRESS`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.102',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/mail?tab=relay`: añade instrucciones visibles para editar/cambiar despues el relay, incluyendo hostname, IP WireGuard, dominio remitente, DNS y refresco de SPF/DKIM/DMARC',
                        ],
                        'en' => [
                            '`/mail?tab=relay`: adds visible instructions for editing/changing the relay later, including hostname, WireGuard IP, sender domain, DNS and SPF/DKIM/DMARC refresh',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.101',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Relay Privado: al instalar o reparar el modo relay, limpia `relayhost`, `transport_maps` y mapas SMTP salientes antiguos para evitar que Postfix siga intentando entregar por proveedores previos como `smtp.*`',
                            'Reparador mail: en modo relay tambien elimina transportes y credenciales SMTP salientes obsoletas antes de reiniciar Postfix',
                        ],
                        'en' => [
                            'Private Relay: when installing or repairing relay mode, clears stale `relayhost`, `transport_maps` and outbound SMTP maps so Postfix no longer keeps delivering through previous providers such as `smtp.*`',
                            'Mail repair: in relay mode also removes obsolete outbound transports and SMTP credentials before restarting Postfix',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.100',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/mail?tab=relay`: los ultimos envios ahora muestran el detalle real de Postfix (`dsn`, `relay` y motivo entre parentesis) para entender por que un envio queda `deferred` o `bounced`',
                        ],
                        'en' => [
                            '`/mail?tab=relay`: recent relay deliveries now show the real Postfix detail (`dsn`, `relay` and parenthesized reason) to explain why a message is `deferred` or `bounced`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.99',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/mail?tab=relay`: añade una guia visible de activacion de dominios relay con los pasos autorizar dominio, publicar DNS en Entregabilidad y crear usuario SMTP',
                            'Relay: explica que `pending` significa DNS incompleto y enlaza directamente a `Entregabilidad` para copiar SPF/DKIM/DMARC/A/PTR',
                            'Relay: muestra el DNS base esperado del relay (`A`, `PTR/rDNS` y endpoint WireGuard STARTTLS)',
                        ],
                        'en' => [
                            '`/mail?tab=relay`: adds a visible relay domain activation guide covering authorize domain, publish DNS in Deliverability and create SMTP user',
                            'Relay: explains that `pending` means incomplete DNS and links directly to `Deliverability` to copy SPF/DKIM/DMARC/A/PTR',
                            'Relay: shows the expected base relay DNS (`A`, `PTR/rDNS` and WireGuard STARTTLS endpoint)',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.98',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Relay domains: guarda `spf_verified`, `dkim_verified` y `dmarc_verified` como booleanos PostgreSQL explicitos (`t/f`) para evitar `invalid input syntax for type boolean: ""`',
                            'Relay SMTP: al crear usuarios SASL, refuerza permisos de `/etc/sasldb2` para que Postfix pueda leer la base de autenticacion y reinicia Postfix',
                        ],
                        'en' => [
                            'Relay domains: stores `spf_verified`, `dkim_verified` and `dmarc_verified` as explicit PostgreSQL booleans (`t/f`) to avoid `invalid input syntax for type boolean: ""`',
                            'SMTP Relay: when creating SASL users, hardens `/etc/sasldb2` permissions so Postfix can read the auth database and restarts Postfix',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.97',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Relay SMTP: los usuarios SASL ahora se crean con el realm del dominio remitente (`mail_outbound_domain`/`mydomain`) en vez del hostname del relay, evitando `454 Temporary authentication failure`',
                        ],
                        'en' => [
                            'SMTP Relay: SASL users are now created with the sender domain realm (`mail_outbound_domain`/`mydomain`) instead of the relay hostname, preventing `454 Temporary authentication failure`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.96',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`/mail`: en modo Relay Privado, `Mail Domains` deja de aparecer fuera de su pestaña y ya no se ofrece como flujo principal para crear buzones',
                            'Relay: crear dominio o usuario SMTP ya no puede terminar en 500 sin contexto; las excepciones se capturan y se muestran como error legible',
                        ],
                        'en' => [
                            '`/mail`: in Private Relay mode, `Mail Domains` no longer appears outside its tab and is no longer offered as the main mailbox flow',
                            'Relay: creating a domain or SMTP user can no longer end in a contextless 500; exceptions are captured and shown as readable errors',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            '`/mail?tab=relay`: añade instrucciones claras para Laravel/SaaS con `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` y STARTTLS',
                            '`/mail/domains/create`: bloquea la creacion de dominios de buzones cuando el modo actual no es Correo Completo y redirige al flujo correcto del relay',
                        ],
                        'en' => [
                            '`/mail?tab=relay`: adds clear Laravel/SaaS instructions with `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` and STARTTLS',
                            '`/mail/domains/create`: blocks mailbox domain creation when the current mode is not Full Mail and redirects to the correct relay flow',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.95',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'OpenDKIM relay/satellite: corrige el timeout causado por `/run/opendkim` creado como `root:root` mientras OpenDKIM intenta crear el socket como usuario `opendkim`',
                            'Reparador mail: el override systemd ahora ejecuta OpenDKIM como servicio `simple` bajo `opendkim:opendkim`, con `RuntimeDirectory` propio y `ExecStart` en foreground',
                            'Reparador mail: elimina `UserID` de `/etc/opendkim.conf` en modo reparacion y anade `postfix` al grupo `opendkim` para poder usar el socket Unix',
                        ],
                        'en' => [
                            'OpenDKIM relay/satellite: fixes the timeout caused by `/run/opendkim` being created as `root:root` while OpenDKIM tries to create the socket as user `opendkim`',
                            'Mail repair: systemd override now runs OpenDKIM as a `simple` service under `opendkim:opendkim`, with its own `RuntimeDirectory` and foreground `ExecStart`',
                            'Mail repair: removes `UserID` from `/etc/opendkim.conf` in repair mode and adds `postfix` to the `opendkim` group for Unix socket access',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.94',
                'date' => '2026-04-25',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            '`/mail`: el reparador local ya no usa el modal nativo del navegador ni una redireccion muda; ahora ejecuta por AJAX y muestra el resultado real',
                            'Reparador mail: errores internos, respuestas no JSON y fallos de systemd/apt se muestran en pantalla con detalle',
                        ],
                        'en' => [
                            '`/mail`: local repair no longer uses the browser native modal or a silent redirect; it now runs via AJAX and shows the real result',
                            'Mail repair: internal errors, non-JSON responses and systemd/apt failures are displayed on screen with detail',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            '`/mail`: SweetAlert2 muestra confirmacion, spinner y fases de reparacion mientras se corrige OpenDKIM/Postfix',
                        ],
                        'en' => [
                            '`/mail`: SweetAlert2 shows confirmation, spinner and repair phases while fixing OpenDKIM/Postfix',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.93',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            '`/mail`: reparador de instalacion local incompleta para casos donde Postfix/OpenDKIM quedaron a medias durante el setup',
                        ],
                        'en' => [
                            '`/mail`: local incomplete installation repair flow for cases where Postfix/OpenDKIM were left half configured during setup',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Reparador mail: recrea `/run/opendkim`, tmpfiles, override systemd, socket local y permisos de OpenDKIM, reinicia OpenDKIM/Postfix y marca el mail local como configurado solo si ambos quedan activos',
                            '`/mail`: detecta restos de instalacion o IP WireGuard no asignada y muestra una accion clara de reparacion en General/Infra',
                        ],
                        'en' => [
                            'Mail repair: recreates `/run/opendkim`, tmpfiles, systemd override, local socket and OpenDKIM permissions, restarts OpenDKIM/Postfix and marks local mail configured only when both are active',
                            '`/mail`: detects installation remnants or an unassigned WireGuard IP and shows a clear repair action in General/Infra',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Instalador mail: tarjetas y modal sin fondos suaves de colores; ahora usan paneles oscuros sobrios con borde de seleccion',
                        ],
                        'en' => [
                            'Mail installer: mode cards and modal no longer use soft colored backgrounds; they now use sober dark panels with selected-state borders',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.92',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Relay/Satellite mail setup: prepara `/run/opendkim`, tmpfiles y override systemd antes de reiniciar OpenDKIM para evitar timeouts del servicio',
                            'Relay/Satellite mail setup: normaliza `UserID opendkim:opendkim` y `/etc/default/opendkim` con el socket esperado',
                            'Tema oscuro: alertas `danger`, `warning`, `success` e `info` usan fondos oscuros y texto legible',
                        ],
                        'en' => [
                            'Relay/Satellite mail setup: prepares `/run/opendkim`, tmpfiles and a systemd override before restarting OpenDKIM to avoid service timeouts',
                            'Relay/Satellite mail setup: normalizes `UserID opendkim:opendkim` and `/etc/default/opendkim` with the expected socket',
                            'Dark theme: `danger`, `warning`, `success` and `info` alerts now use dark backgrounds and readable text',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Instalador mail: las tarjetas de modo tienen descripcion mas clara y legible sobre fondo oscuro',
                        ],
                        'en' => [
                            'Mail installer: mode cards now have clearer, more readable descriptions on dark backgrounds',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.91',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Instalador mail local: corregido el endpoint de progreso para importar `MailService`, evitando errores 500 que la UI mostraba como "Error de conexion, reintentando..."',
                            'Instalador mail local: Relay Privado valida que la IP WireGuard indicada este asignada realmente al servidor antes de lanzar Postfix',
                            'Tema oscuro: inputs con autofill de Chrome mantienen fondo oscuro y texto blanco',
                        ],
                        'en' => [
                            'Local mail installer: fixed progress endpoint by importing `MailService`, preventing 500 errors shown by the UI as "connection error, retrying"',
                            'Local mail installer: Private Relay now validates that the selected WireGuard IP is actually assigned to the server before launching Postfix',
                            'Dark theme: Chrome autofilled inputs keep a dark background and white text',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Instalador mail: respuestas no JSON o errores del endpoint de progreso se muestran en pantalla con detalle en vez de quedar en reintentos silenciosos',
                        ],
                        'en' => [
                            'Mail installer: non-JSON responses or progress endpoint errors are shown on screen with detail instead of silent retries',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.90',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/docs/mail-modes` y modal de instalacion mail: ejemplos neutralizados con dominios genericos, sin hosts privados del entorno',
                            'Setup inicial: nueva seccion de firewall que detecta firewall activo y permite abrir SSH/puerto panel solo para una IP o rango de confianza',
                            'Setup inicial: si no hay firewall activo, ofrece preparar UFW con `deny incoming`, `allow outgoing`, SSH y puerto panel restringidos antes de activarlo',
                            'Login: ahora muestra mensajes `success` y `warning` del setup, no solo errores',
                        ],
                        'en' => [
                            '`/docs/mail-modes` and mail installer modal: examples now use generic domains, without private environment hostnames',
                            'First setup: new firewall section detects an active firewall and can open SSH/panel port only for a trusted IP or range',
                            'First setup: when no active firewall is detected, it offers to prepare UFW with `deny incoming`, `allow outgoing`, SSH and panel port restricted before enabling it',
                            'Login: now shows setup `success` and `warning` messages, not only errors',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.89',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            '`/docs/mail-modes`: primera pagina de documentacion interna para explicar Satellite, Relay Privado, Correo Completo y SMTP Externo',
                        ],
                        'en' => [
                            '`/docs/mail-modes`: first internal documentation page explaining Satellite, Private Relay, Full Mail and External SMTP',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            '`/mail?tab=general`: instalador de mail con modal de ayuda para elegir modo, ejemplos de uso y diferencias entre SaaS local, relay WireGuard y buzones completos',
                            '`/mail?tab=general`: textos ampliados para hostname, DNS, PTR/rDNS, Let\'s Encrypt, WireGuard, credenciales SMTP y confirmacion de admin',
                            '`/mail?tab=general`: recomendacion dinamica segun el modo seleccionado, con ejemplos genericos de envio por VPN y convivencia gradual con proveedores SMTP externos',
                            '`/settings/updates`: el check remoto resuelve el SHA real de `origin/main` y lee GitHub raw por commit para evitar cache stale de `main`',
                        ],
                        'en' => [
                            '`/mail?tab=general`: mail installer now includes a help modal to choose the mode, with practical examples for local SaaS, WireGuard relay and full mailboxes',
                            '`/mail?tab=general`: expanded copy for hostname, DNS, PTR/rDNS, Let\'s Encrypt, WireGuard, SMTP credentials and admin confirmation',
                            '`/mail?tab=general`: dynamic recommendation based on selected mode, with generic examples for VPN relay and gradual coexistence with external SMTP providers',
                            '`/settings/updates`: remote check resolves the real `origin/main` SHA and reads GitHub raw by commit to avoid stale `main` cache',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.88',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/mail` reorganizado en tabs persistentes para reducir densidad y conservar el tab activo al recargar',
                            '`/mail`: estado real del servicio visible en General (instalado, no instalado, slave gestionado desde master, SMTP externo o con alertas)',
                            '`/mail/domains/create`: formulario adaptado al tema oscuro y bloqueo visual cuando no hay backend de correo disponible',
                        ],
                        'en' => [
                            '`/mail` reorganized into persistent tabs to reduce density and keep the active tab after reload',
                            '`/mail`: real service state shown in General (installed, not installed, slave managed from master, external SMTP or with alerts)',
                            '`/mail/domains/create`: form adjusted for the dark theme and visually blocked when no mail backend is available',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            '`/settings/updates`: los updates web se ejecutan fuera del cgroup del panel con `systemd-run`, evitando que el reinicio mate el updater',
                            '`/settings/updates`: recuperacion de updates atascados cuando la version local ya alcanzo la remota y no hay unidad activa',
                            '`/mail/domains/create`: bloqueo backend para impedir crear dominios sin servidor local configurado ni nodo remoto online',
                        ],
                        'en' => [
                            '`/settings/updates`: web updates now run outside the panel cgroup with `systemd-run`, preventing service restart from killing the updater',
                            '`/settings/updates`: recovery for stuck updates when the local version already reached the remote one and no update unit is active',
                            '`/mail/domains/create`: backend guard prevents creating domains without configured local mail or an online remote node',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.87',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Roundcube configura automaticamente plugins `password` y `managesieve` para cambio de password, filtros, vacaciones/autoresponder y reenvios',
                            'Mail full setup instala y activa Dovecot `Sieve/ManageSieve` en nuevas instalaciones',
                            '`/mail`: boton para activar `Sieve/ManageSieve` en instalaciones existentes, local o en nodos mail remotos',
                            '`/mail`: hostnames webmail adicionales para publicar el mismo Roundcube como `webmail.cliente.com`',
                            'Edicion de buzon: autoresponder conectado a Sieve en el nodo de correo',
                        ],
                        'en' => [
                            'Roundcube now configures `password` and `managesieve` plugins for password changes, filters, vacation/autoreply and forwards',
                            'Full mail setup installs and enables Dovecot `Sieve/ManageSieve` on new installations',
                            '`/mail`: button to enable `Sieve/ManageSieve` on existing local or remote mail nodes',
                            '`/mail`: additional webmail hostnames to publish the same Roundcube as `webmail.customer.com`',
                            'Mailbox edit: autoresponder connected to Sieve on the mail node',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Roundcube queda preparado para multi-dominio webmail sin instalar varias copias',
                            '`repair-caddy-routes.php` reinyecta tambien los hostnames webmail adicionales configurados',
                        ],
                        'en' => [
                            'Roundcube is ready for multi-domain webmail without installing multiple copies',
                            '`repair-caddy-routes.php` also reapplies configured additional webmail hostnames',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.86',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            '`/mail`: proveedor webmail configurable con Roundcube como primer proveedor soportado',
                            'Instalador bajo demanda de Roundcube con configuracion IMAP/SMTP y ruta Caddy para el hostname webmail',
                            'Settings `mail_webmail_*` para preparar futuros proveedores como SnappyMail o SOGo',
                        ],
                        'en' => [
                            '`/mail`: configurable webmail provider with Roundcube as the first supported provider',
                            'On-demand Roundcube installer with IMAP/SMTP config and Caddy route for the webmail hostname',
                            '`mail_webmail_*` settings prepare future providers such as SnappyMail or SOGo',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            '`/mail`: nueva tarjeta Webmail con fases, estado de instalacion y enlace directo',
                            'La instalacion de webmail requiere accion explicita y password admin; no se ejecuta durante updates',
                            '`repair-caddy-routes.php` repara tambien la ruta webmail instalada tras reinicios o reloads de Caddy',
                        ],
                        'en' => [
                            '`/mail`: new Webmail card with phases, install status and direct link',
                            'Webmail installation requires explicit admin action and password; it does not run during updates',
                            '`repair-caddy-routes.php` also repairs the installed webmail route after Caddy restarts or reloads',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.85',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Relay privado: los nuevos usuarios SMTP guardan la password cifrada y recuperable para poder migrar el relay sin reconfigurar apps cliente',
                            '`/mail`: nuevo migrador de correo con preflight seguro para `satellite`, `relay` y `full`',
                            '`/mail`: migracion de `relay privado` a otro nodo, importando dominios DKIM y usuarios SASL recuperables',
                        ],
                        'en' => [
                            'Private relay: new SMTP users store a recoverable encrypted password so the relay can be migrated without reconfiguring client apps',
                            '`/mail`: new mail migrator with safe preflight for `satellite`, `relay` and `full`',
                            '`/mail`: private relay migration to another node, importing DKIM domains and recoverable SASL users',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            '`/mail`: la tabla de usuarios relay indica si la credencial es recuperable (`cifrada`) o legacy',
                            'Migrador full mail: bloqueado en preflight hasta implementar rsync/corte controlado de Maildirs',
                        ],
                        'en' => [
                            '`/mail`: relay users table shows whether credentials are recoverable (`encrypted`) or legacy',
                            'Full mail migrator: blocked at preflight until controlled Maildir rsync/cutover is implemented',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.84',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/settings/updates`: el polling web detecta fin de update, cambio de version y reinicio del panel con cache-busting, recargando automaticamente al terminar',
                            '`/mail?setup=1`: limpieza de placeholders/autofill en SMTP externo, relay WireGuard y passwords para evitar valores pegados por el navegador',
                            'Relay privado: la IP publica del relay es opcional; si queda vacia, el instalador detecta la IPv4 publica del nodo y la guarda para SPF/PTR/blacklists',
                            'SMTP externo: `From name` deja de tener valor hardcodeado por defecto y queda vacio salvo que el admin lo defina',
                        ],
                        'en' => [
                            '`/settings/updates`: web polling detects update completion, version changes and panel restart with cache-busting, then reloads automatically',
                            '`/mail?setup=1`: cleaned placeholders/autofill handling for external SMTP, WireGuard relay and password fields to avoid browser-injected values',
                            'Private relay: public relay IP is optional; when left empty, installer detects the node public IPv4 and stores it for SPF/PTR/blacklists',
                            'External SMTP: `From name` no longer has a hardcoded default and stays empty unless the admin sets it',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.83',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Mail setup incorpora `Relay Privado (WireGuard)`: un relay SMTP propio accesible solo por VPN',
                            'Relay privado instala Postfix + OpenDKIM multi-dominio + SASL, sin Dovecot/Rspamd ni recepcion publica',
                            '`/mail`: gestion de dominios autorizados del relay con DKIM independiente y usuarios SMTP SASL',
                            'Satellite mode puede usar relay privado primario y SMTP externo como fallback mediante healthcheck local',
                        ],
                        'en' => [
                            'Mail setup adds `Private Relay (WireGuard)`: a self-hosted SMTP relay reachable only over VPN',
                            'Private relay installs Postfix + multi-domain OpenDKIM + SASL, without Dovecot/Rspamd or public inbound mail',
                            '`/mail`: manage relay authorized domains with independent DKIM and SMTP SASL users',
                            'Satellite mode can use a private relay as primary and external SMTP as fallback through local health checks',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Entregabilidad muestra puntuacion SPF/DKIM/DMARC/PTR/blacklists y soporta dominios del relay privado',
                            'Setup full mail evita here-strings en el preseed de Postfix para funcionar en shells no interactivos',
                        ],
                        'en' => [
                            'Deliverability now shows SPF/DKIM/DMARC/PTR/blacklist score and supports private relay domains',
                            'Full mail setup avoids here-strings during Postfix preseed for non-interactive shells',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.82',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Mail setup con tres modos: `Solo Envio (Satellite)`, `Correo Completo` y `SMTP Externo`, explicados de forma clara desde la UI',
                            'Satellite mode instala solo Postfix + OpenDKIM para enviar notificaciones, sin Dovecot/Rspamd y sin abrir puertos de entrada',
                            '`/mail`: panel de entregabilidad DNS con SPF, DKIM, DMARC, A, PTR/rDNS, blacklists y registros recomendados copiables',
                            'Endpoint local `GET /api/internal/smtp-config` para que apps PHP/Laravel del mismo servidor lean la configuracion SMTP con token',
                        ],
                        'en' => [
                            'Mail setup now supports three modes: `Send Only (Satellite)`, `Full Mail` and `External SMTP`, with clear UI descriptions',
                            'Satellite mode installs only Postfix + OpenDKIM for outbound notifications, without Dovecot/Rspamd and without opening inbound ports',
                            '`/mail`: deliverability dashboard with SPF, DKIM, DMARC, A, PTR/rDNS, blacklists and copyable recommended DNS records',
                            'Local `GET /api/internal/smtp-config` endpoint lets same-server PHP/Laravel apps read SMTP config via token',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Healthcheck mail distingue `full`, `satellite` y `external`; los modos sin buzones ya no se marcan degradados por no tener DB/Dovecot/puertos entrantes',
                            'Ejemplo Laravel en `config/examples/laravel-mail-config.php` para integrar apps locales con el SMTP del panel',
                        ],
                        'en' => [
                            'Mail healthcheck now distinguishes `full`, `satellite` and `external`; mailbox-less modes are no longer degraded for missing DB/Dovecot/inbound ports',
                            'Laravel example added at `config/examples/laravel-mail-config.php` for local app integration with panel SMTP',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.81',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Mail node DB healthcheck: `cluster-worker` valida PostgreSQL local, lectura real con `musedock_mail`, lag de replica, Maildir y PTR/rDNS en nodos con servicio `mail`',
                            '`/mail`: banners y columnas de salud DB/lag/PTR para detectar nodos de correo degradados aunque SMTP/IMAP sigan escuchando',
                            'Cola cluster: acciones `mail_*` pausadas automaticamente cuando la DB local del nodo mail cae o el lag supera el umbral critico',
                        ],
                        'en' => [
                            'Mail node DB healthcheck: `cluster-worker` validates local PostgreSQL, real `musedock_mail` reads, replica lag, Maildir and PTR/rDNS on nodes with the `mail` service',
                            '`/mail`: DB/lag/PTR health banners and columns detect degraded mail nodes even when SMTP/IMAP ports are still open',
                            'Cluster queue: `mail_*` actions are automatically paused when the mail node local DB is down or lag exceeds the critical threshold',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Acciones `mail_*` con idempotency key para evitar duplicados pendientes por nodo y destino',
                            'Documentado procedimiento manual de failover PostgreSQL en `docs/FAILOVER.md`',
                        ],
                        'en' => [
                            '`mail_*` actions now use idempotency keys to avoid duplicate pending node/target operations',
                            'Manual PostgreSQL failover procedure documented in `docs/FAILOVER.md`',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.80',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`Settings → Cluster → Nodos`: boton de edicion rapida junto al nombre para cambiar la etiqueta visible del nodo',
                            'La edicion reutiliza `update-node` y solo cambia el nombre local; no toca URL, token, servicios ni configuracion remota del slave',
                        ],
                        'en' => [
                            '`Settings → Cluster → Nodes`: quick edit button next to the node name to rename the visible node label',
                            'The edit action reuses `update-node` and only changes the local name; URL, token, services and remote slave configuration are untouched',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.79',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`Settings → Cluster → Archivos`: exclusiones base visibles y editables desde UI para `rsync/HTTPS` y `lsyncd`',
                            '`FileSyncService`: las exclusiones internas se cargan desde settings con defaults seguros como fallback, en vez de depender solo de constantes hardcodeadas',
                            'El calculo de `Esperado slave` usa las mismas exclusiones editables que el sync real',
                        ],
                        'en' => [
                            '`Settings → Cluster → Files`: base exclusions are now visible and editable from the UI for `rsync/HTTPS` and `lsyncd`',
                            '`FileSyncService`: internal exclusions are loaded from settings with safe defaults as fallback instead of relying only on hardcoded constants',
                            '`Expected slave` calculation now uses the same editable exclusions as the real sync path',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.78',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/accounts`: la cabecera aclara que el disco se lee de cache/BD y no ejecuta `du` en cada carga de pagina',
                            '`monitor-collector`: el calculo local de `disk_used_mb` se limita a un ciclo de 10 minutos para evitar carga innecesaria',
                            '`filesync-worker`: el disco real del slave y el esperado en master se recalculan y persisten cada 10 minutos, desacoplados del intervalo de sync de archivos',
                        ],
                        'en' => [
                            '`/accounts`: header now states that disk values are read from DB/cache and no `du` runs on page load',
                            '`monitor-collector`: local `disk_used_mb` calculation is throttled to a 10-minute cycle to avoid unnecessary load',
                            '`filesync-worker`: real slave disk and expected master replica values are recalculated and persisted every 10 minutes, independently from the file sync interval',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.77',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/accounts`: resumen con metricas etiquetadas (`Hostings`, `Local`, `Slave real`, `Esperado slave`, `Estado replica`, `BW`) en vez de numeros sueltos',
                            'Estado de replica explicito: muestra `OK`, `Faltan X`, `Sobran X` o `Pendiente` segun diferencia entre esperado en slave y real medido en slave',
                            'Si todavia no existe calculo esperado, la UI muestra `Esperado slave: pendiente` hasta el siguiente ciclo de `filesync-worker`',
                        ],
                        'en' => [
                            '`/accounts`: summary now uses labeled metrics (`Hostings`, `Local`, `Slave real`, `Expected slave`, `Replica status`, `BW`) instead of loose numbers',
                            'Explicit replica status: shows `OK`, `Missing X`, `Extra X` or `Pending` based on expected-vs-real slave size',
                            'When the expected calculation is not available yet, UI shows `Expected slave: pending` until the next `filesync-worker` cycle',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.76',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/accounts` header UX: acciones arriba y resumen debajo para evitar cabecera rota, botones desproporcionados y saltos de layout',
                            '`/accounts` (solo Master): comparativa por slave con `local` (master bruto), `real slave` (du remoto) y `estimado` (master con mismas exclusiones de sync)',
                            'Nuevo gap `estimado vs real` por slave para distinguir desviaciones reales de sincronizacion frente a diferencias esperadas por exclusiones',
                        ],
                        'en' => [
                            '`/accounts` header UX: actions moved above and summary below to avoid broken header layout and oversized buttons',
                            '`/accounts` (Master only): per-slave comparison with `local` (master raw), `real slave` (remote du) and `estimated` (master with same sync exclusions)',
                            'New `estimated vs real` gap per slave to distinguish actual sync drift from expected exclusion-driven differences',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'filesync-worker ahora persiste por nodo `master_total_mb`, `master_replicable_mb` y `remote_total_mb` para que `/accounts` use datos consistentes y auditables',
                        ],
                        'en' => [
                            'filesync-worker now persists per-node `master_total_mb`, `master_replicable_mb` and `remote_total_mb` so `/accounts` can render consistent, auditable values',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.75',
                'date' => '2026-04-24',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            '`/accounts` (solo Master): nuevo indicador de disco replicado por slave (`cloud-arrow-down`) para comparar facilmente local vs replica',
                            'Contexto en UI: aclarado que `disk_used_mb` local viene de cache en BD (~5 min por monitor-collector) y que la replica se refresca por ciclo de filesync-worker',
                        ],
                        'en' => [
                            '`/accounts` (Master only): new replicated-disk indicator per slave (`cloud-arrow-down`) to clearly compare local vs replica usage',
                            'UI context: clarified that local `disk_used_mb` is DB-cached (~5 min via monitor-collector) and replica totals refresh on filesync-worker cycles',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'filesync-worker ahora persiste total remoto por slave + timestamp en `panel_settings` (`filesync_remote_total_mb_node_{id}`) para alimentar la vista sin calculos ad-hoc',
                        ],
                        'en' => [
                            'filesync-worker now persists per-slave remote totals + timestamp in `panel_settings` (`filesync_remote_total_mb_node_{id}`) so UI can read stable values without ad-hoc calculations',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.74',
                'date' => '2026-04-23',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Cluster legacy-safe queue: `ClusterService` detecta en runtime si existe `cluster_nodes.standby`; si falta en un nodo legacy, omite el filtro `n.standby` para evitar `SQLSTATE[42703]` en el worker',
                            'Compatibilidad en nodos mixtos: `getActiveNodes()` usa fallback sin standby cuando el esquema todavia no tiene esa columna, evitando caidas durante ventanas de update',
                        ],
                        'en' => [
                            'Legacy-safe cluster queue: `ClusterService` now checks at runtime whether `cluster_nodes.standby` exists; when missing on legacy nodes, it skips the `n.standby` filter to avoid worker `SQLSTATE[42703]` errors',
                            'Mixed-node compatibility: `getActiveNodes()` now falls back to non-standby queries when schema lag exists, preventing update-window worker failures',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.73',
                'date' => '2026-04-23',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Cluster schema backfill: columnas `cluster_nodes.standby`, `standby_since` y `standby_reason` añadidas en nodos legacy para evitar errores de `cluster-worker` tras update',
                        ],
                        'en' => [
                            'Cluster schema backfill: `cluster_nodes.standby`, `standby_since` and `standby_reason` columns added on legacy nodes to prevent post-update `cluster-worker` errors',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.72',
                'date' => '2026-04-23',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Caddy mixed-mode hardening: el auto-repair del panel deja de inyectar `:8444` en `srv0`; ahora usa servidor dedicado `srv_panel_admin` cuando corresponde',
                            'Update/cluster safe-guard: si `PANEL_PORT` lo sirve un server externo del Caddyfile (ej. `srv1`), se omite la mutacion de rutas/politicas runtime del panel para no romper dominios productivos',
                            'Panel route targeting: `panel-fallback-route` y `panel-domain-route` se aplican solo en servidores gestionados por el panel (`srv0` legacy o `srv_panel_admin`), evitando pisar configuraciones ajenas',
                        ],
                        'en' => [
                            'Caddy mixed-mode hardening: panel auto-repair no longer injects `:8444` into `srv0`; it now uses dedicated `srv_panel_admin` where applicable',
                            'Update/cluster safe-guard: when `PANEL_PORT` is owned by an external Caddyfile server (e.g. `srv1`), runtime panel route/policy mutations are skipped to avoid breaking production domains',
                            'Panel route targeting: `panel-fallback-route` and `panel-domain-route` are applied only on panel-managed servers (`srv0` legacy or `srv_panel_admin`), preventing foreign config clobbering',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Nuevo `.env` opcional `CADDY_PANEL_SERVER_NAME` para personalizar el server runtime dedicado del panel',
                        ],
                        'en' => [
                            'New optional `.env` key `CADDY_PANEL_SERVER_NAME` to customize the panel dedicated runtime server name',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.71',
                'date' => '2026-04-23',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Cloudflare secrets-at-rest: `failover_cf_accounts` se normaliza siempre cifrado al guardar (aunque llegue token en claro desde flujo legacy)',
                            'Auto-migracion silenciosa: al leer cuentas Cloudflare, si detecta token legacy en claro, lo recifra automaticamente en `panel_settings` sin romper compatibilidad',
                        ],
                        'en' => [
                            'Cloudflare secrets-at-rest: `failover_cf_accounts` is now always normalized encrypted when saved (even if legacy plain token input arrives)',
                            'Silent auto-migration: while reading Cloudflare accounts, any detected legacy plain token is automatically re-encrypted in `panel_settings` with backward compatibility',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.70',
                'date' => '2026-04-23',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            'Firewall UI: botones Activar/Desactivar tambien disponibles para iptables (ademas de UFW), con deteccion de estado en pantalla',
                            'Seguridad firewall: activar/desactivar iptables requiere confirmacion con contrasena admin igual que UFW',
                        ],
                        'en' => [
                            'Firewall UI: Enable/Disable buttons now available for iptables too (in addition to UFW), with on-screen state detection',
                            'Firewall security: enabling/disabling iptables now requires admin-password confirmation, same as UFW',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Controlador firewall: acciones de activar/desactivar ya no estan hardcodeadas a UFW; ahora enrutan segun tipo detectado (`ufw` o `iptables`)',
                        ],
                        'en' => [
                            'Firewall controller: enable/disable actions are no longer hardcoded to UFW; now route by detected type (`ufw` or `iptables`)',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.69',
                'date' => '2026-04-23',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            'Firewall (UFW): activar/desactivar ahora requiere confirmacion con contrasena de administrador en modal, para evitar cambios accidentales o sin autorizacion',
                            'TLS panel (Settings > Servidor): nueva formula operativa visible para renovacion HTTP-01 con ventana corta de firewall (abrir 80/443, reparar Caddy, verificar y cerrar)',
                        ],
                        'en' => [
                            'Firewall (UFW): enable/disable now requires admin-password confirmation in modal, preventing accidental or unauthorized changes',
                            'Panel TLS (Settings > Server): new visible operational recipe for HTTP-01 renewal with a short firewall window (open 80/443, repair Caddy, verify, then close)',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.68',
                'date' => '2026-04-23',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Sync Cloudflare master→slave: corregido payload para enviar `cf_accounts` en formato raw cifrado (no decriptado), restaurando la propagacion fiable de token a `/etc/default/caddy` en slaves',
                            'Seguridad en slave: al recibir `cf_accounts`, los tokens se normalizan a cifrados antes de guardar en `panel_settings` (compatibilidad con payloads legacy en texto plano)',
                            'Compatibilidad update token: `sync-failover-config` acepta token legacy en claro para ejecutar `update-caddy-token.sh` y luego persiste cifrado en BD',
                        ],
                        'en' => [
                            'Cloudflare master→slave sync: fixed payload to send `cf_accounts` as raw encrypted data (not decrypted), restoring reliable token propagation to `/etc/default/caddy` on slaves',
                            'Slave security: incoming `cf_accounts` tokens are normalized to encrypted-at-rest before saving into `panel_settings` (compatibility with legacy plain-text payloads)',
                            'Token-update compatibility: `sync-failover-config` now accepts legacy plain tokens for `update-caddy-token.sh` execution and then persists encrypted in DB',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.67',
                'date' => '2026-04-23',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            'Dashboard SSL warning: texto aclarado para indicar que la falta de `CLOUDFLARE_API_TOKEN` afecta especificamente a flujos DNS-01 (dominios proxied y panel DNS-01), evitando confundirlo con todos los certificados',
                            'Dashboard SSL warning (slave): mensaje actualizado para explicar que la propagacion desde master requiere guardar cuentas Cloudflare con «Actualizar token de Caddy» y que no debe hacerse manual en cada slave si sync fue correcto',
                            'Dashboard UX: añadido boton visible «No mostrar mas» en el aviso de token Cloudflare (ademas del cierre rapido)',
                        ],
                        'en' => [
                            'Dashboard SSL warning: clarified copy to indicate missing `CLOUDFLARE_API_TOKEN` specifically affects DNS-01 flows (proxied domains and panel DNS-01), avoiding confusion with all certificates',
                            'Dashboard SSL warning (slave): updated message clarifies propagation from master requires saving Cloudflare accounts with “Update Caddy token”, so per-slave manual edits are not needed when sync succeeds',
                            'Dashboard UX: added explicit “Do not show again” button on Cloudflare token warning (in addition to quick close)',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.66',
                'date' => '2026-04-23',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            'UX TLS (Settings > Servidor): ayuda contextual ampliada para distinguir uso de Email ACME, fallback por IP y escenario HSTS `includeSubDomains`',
                            'Guia operativa en UI: recomendaciones explicitas para acceso admin por IP (`:8444`) y uso de DNS-01 cuando se quiere certificado publico sin abrir puertos',
                        ],
                        'en' => [
                            'TLS UX (Settings > Server): expanded contextual guidance for ACME email usage, IP fallback, and `includeSubDomains` HSTS scenarios',
                            'Operational UI guide: explicit recommendations for admin IP access (`:8444`) and DNS-01 when public certs are required without opening ports',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.65',
                'date' => '2026-04-23',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Settings TLS panel: en modo `self_signed` el email ACME deja de persistirse para evitar arrastrar valores legacy al volver a abrir la pantalla',
                        ],
                        'en' => [
                            'Panel TLS settings: in `self_signed` mode ACME email is no longer persisted, avoiding legacy carry-over values in the UI',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.64',
                'date' => '2026-04-23',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Settings > Server > Email ACME: eliminado fallback visual hardcoded `admin@musedock.com`; ahora muestra placeholder neutral `webmaster@domain.com` cuando no hay valor guardado',
                            'Guardado TLS del panel: el email ACME solo es obligatorio en modos `http01`/`dns01`; en `self_signed` puede quedar vacio sin forzar un valor por defecto',
                        ],
                        'en' => [
                            'Settings > Server > ACME email: removed hardcoded visual fallback `admin@musedock.com`; now uses neutral placeholder `webmaster@domain.com` when unset',
                            'Panel TLS save flow: ACME email is now required only for `http01`/`dns01`; `self_signed` can remain empty without forced defaults',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.63',
                'date' => '2026-04-23',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'TLS panel por IP: nueva policy dedicada con certificado interno para `server_ip`/IPs del nodo, evitando bloqueo de acceso admin por IP cuando ACME falla',
                            'Hardening TLS admin: el fallback por IP ya no depende del catch-all ACME de hostings, evitando mezclar disponibilidad del panel con certificados publicos de clientes',
                        ],
                        'en' => [
                            'Panel IP TLS: new dedicated internal-certificate policy for `server_ip`/node IPs, preventing admin IP lockout when ACME fails',
                            'Admin TLS hardening: IP fallback no longer depends on hosting catch-all ACME policy, keeping panel availability separated from customer public certs',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.62',
                'date' => '2026-04-23',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'HSTS del panel: desactivado por defecto en el puerto admin para evitar bloqueos persistentes de navegador tras cambios de certificado',
                            'TLS admin anti-lockout: al cambiar entre cert publico/interno ya no se queda el acceso atrapado por cache HSTS en Chrome',
                        ],
                        'en' => [
                            'Panel HSTS: disabled by default on admin port to avoid persistent browser lockouts after certificate mode changes',
                            'Admin TLS anti-lockout: switching between public/internal cert modes no longer traps access behind stale Chrome HSTS cache',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Nueva variable `PANEL_HSTS_ENABLED` en instalador/update/.env.example para habilitar HSTS solo cuando se quiera explicitamente',
                        ],
                        'en' => [
                            'New `PANEL_HSTS_ENABLED` variable in installer/update/.env.example so HSTS is opt-in only',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.61',
                'date' => '2026-04-23',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'TLS del panel (Settings > Servidor): nuevos 3 modos para el puerto admin (self-signed, HTTP-01/TLS-ALPN-01 y DNS-01 con proveedor DNS configurable)',
                            'DNS-01 multi-proveedor para el panel: soporte por nombre de modulo Caddy (`dns.providers.<proveedor>`) + configuracion JSON del provider (no solo Cloudflare)',
                            'Setup first-run: bloque informativo de seguridad/TLS para explicar diferencias entre self-signed, HTTP-01 y DNS-01 antes de crear el admin',
                        ],
                        'en' => [
                            'Panel TLS (Settings > Server): new 3-mode admin-port TLS model (self-signed, HTTP-01/TLS-ALPN-01 and DNS-01 with configurable DNS provider)',
                            'Multi-provider DNS-01 for panel TLS: support via Caddy module name (`dns.providers.<provider>`) + provider JSON config (not Cloudflare-only)',
                            'First-run setup: security/TLS guidance block explaining self-signed vs HTTP-01 vs DNS-01 before admin creation',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Caddy panel route: ahora usa siempre el `PANEL_PORT` real (ya no hardcoded) y mantiene coherencia entre URL mostrada, fallback y reglas',
                            'Politicas TLS del panel: se gestionan de forma dedicada por hostname del panel para no mezclar decision de cert admin con TLS general de hostings',
                            'Installer (shell): resumen final ampliado con instrucciones claras de los 3 modelos de certificacion del panel admin y requisitos de cada uno',
                        ],
                        'en' => [
                            'Caddy panel route: now always uses real `PANEL_PORT` (no hardcoded value), keeping URL/fallback/rules consistent',
                            'Panel TLS policies: now managed per panel hostname so admin cert strategy is separated from general hosting TLS policies',
                            'Installer (shell): expanded final output with clear instructions for the 3 admin-panel certificate models and their requirements',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Panel TLS anti-lockout: en modos ACME (`http01` y `dns01`) se añade fallback interno para evitar `ERR_SSL_PROTOCOL_ERROR` cuando ACME falla',
                            'Settings server save: validaciones de DNS-01 (dominio requerido, proveedor valido, JSON valido, email ACME valido)',
                            'Limpieza TLS del panel: al quitar dominio del panel, se elimina tambien la policy TLS dedicada para evitar estado residual',
                            'URL de panel en UI: para hostname configurado muestra acceso correcto por puerto admin (`https://dominio:8444`), evitando confusion con 443',
                        ],
                        'en' => [
                            'Panel TLS anti-lockout: ACME modes (`http01` and `dns01`) now include internal fallback to avoid `ERR_SSL_PROTOCOL_ERROR` when ACME fails',
                            'Server settings save: DNS-01 validation added (hostname required, provider format, valid JSON, valid ACME email)',
                            'Panel TLS cleanup: when panel hostname is removed, dedicated panel TLS policy is removed too (no stale policy leftovers)',
                            'Panel URL in UI: hostname access now explicitly uses admin port (`https://domain:8444`), avoiding confusing 443 assumptions',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.60',
                'date' => '2026-04-23',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'CLI de reparacion Caddy: nuevo comando `php cli/repair-caddy-routes.php` para validar y reparar listeners/politicas/rutas del panel',
                        ],
                        'en' => [
                            'Caddy repair CLI: new `php cli/repair-caddy-routes.php` command to validate and repair panel listeners/policies/routes',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Caddy self-heal reforzado: normalizacion de `srv0` ante estados mixtos (`listen`/`routes` nulos o incompletos) y compatibilidad con despliegues sin modulo DNS Cloudflare',
                            'Updater endurecido: `bin/update.sh` corta la actualizacion cuando falla una migracion y evita continuar en estado parcialmente aplicado',
                            'Cluster heartbeat mas robusto: se reduce el falso positivo de "Master caido" cuando el problema real es el listener local del panel en el slave',
                            'Mantenimiento de cron mas estable: normalizacion de variables de entorno y ejecucion escalonada para tareas de verificacion Caddy/plugins',
                        ],
                        'en' => [
                            'Hardened Caddy self-heal: `srv0` normalization for mixed states (`listen`/`routes` null or incomplete) and compatibility with deployments without Cloudflare DNS module',
                            'Hardened updater: `bin/update.sh` now stops the update when a migration fails, preventing partially-applied states',
                            'More robust cluster heartbeat: reduces false "Master down" alerts when the actual issue is the slave local panel listener',
                            'More stable cron maintenance: normalized env variables and staggered execution for Caddy/plugins verification tasks',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Migraciones: corregido fallo en nodos legacy donde faltaba `hosting_subdomains` al aplicar `2026_04_03_000004_add_hosting_type_to_subdomains`',
                            'Schema de ancho de banda: migracion de reparacion para crear/ajustar tablas faltantes y eliminar error 500 en `/accounts` por `hosting_bandwidth` inexistente',
                            'Caddy API: corregidos flujos que provocaban estados invalidos (409 en `listen`, rutas perdidas o `routes` nulo) tras updates/reloads',
                            'Panel domain route: re-creacion y sincronizacion de ruta HTTPS del dominio del panel con fallback operativo del puerto administrativo',
                        ],
                        'en' => [
                            'Migrations: fixed legacy-node failure when `hosting_subdomains` was missing while applying `2026_04_03_000004_add_hosting_type_to_subdomains`',
                            'Bandwidth schema: repair migration now creates/fixes missing tables and removes `/accounts` 500 errors caused by missing `hosting_bandwidth`',
                            'Caddy API: fixed flows that produced invalid states (409 on `listen`, lost routes or null `routes`) after updates/reloads',
                            'Panel domain route: restored and synchronized panel HTTPS domain route while keeping administrative-port fallback operational',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.59',
                'date' => '2026-04-23',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            'Monitoring (7d/30d/1y): graficas de administracion ajustadas para lectura operativa — linea principal en AVG y linea secundaria en P95 (en lugar de mostrar solo picos)',
                            'Monitoring tooltips: en rangos agregados muestran avg/p95/peak para evitar interpretaciones alarmistas por picos puntuales',
                            'Monitoring data model: agregados horarios y diarios ahora incluyen p95_val para soportar visualizacion y analisis de percentiles',
                            'Alerts en /monitor: paginacion real por API (page/per_page), contador total y navegacion Prev/Next',
                            'Alerts en /monitor: selector de tamanyo por pagina (20/50/100) con refresco inmediato',
                            'UI /monitor: afinado visual de bordes en controles de paginacion y selector para integracion con tema dark',
                        ],
                        'en' => [
                            'Monitoring (7d/30d/1y): admin charts tuned for operational reading — main line uses AVG and secondary line uses P95 (instead of showing only peaks)',
                            'Monitoring tooltips: aggregated ranges now show avg/p95/peak to avoid alarmist interpretation from isolated spikes',
                            'Monitoring data model: hourly and daily aggregates now include p95_val to support percentile visualization and analysis',
                            'Alerts in /monitor: real API pagination (page/per_page), total counter and Prev/Next navigation',
                            'Alerts in /monitor: page-size selector (20/50/100) with immediate refresh',
                            'UI /monitor: visual refinement of borders in pagination controls and selector for better dark theme integration',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Login: placeholder de usuario cambiado de \"admin\" a \"Nombre de usuario\" y placeholder de contrasenya a \"Password\" para evitar confusiones en primer acceso',
                            'Alerts /monitor: ya no se recortan en frontend a 20 fijos; ahora se respetan paginas completas desde backend',
                        ],
                        'en' => [
                            'Login: username placeholder changed from \"admin\" to \"Nombre de usuario\" and password placeholder to \"Password\" to reduce first-login confusion',
                            'Alerts /monitor: no longer hard-truncated to 20 on frontend; full backend pages are now respected',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.58',
                'date' => '2026-04-22',
                'badge' => 'success',
                'changes' => [
                    'improved' => [
                        'es' => [
                            'Cluster TLS: validacion interna endurecida con soporte de CA/pinning para conexiones entre nodos',
                            'Health checks de cluster: mejor diagnostico de heartbeat caido con mensajes mas claros en panel y logs',
                            'Monitoring: optimizada carga inicial de /monitor para reducir latencia con historicos amplios',
                            'Release ops: flujo de versionado simplificado para publicar version/tag en Git con un solo script',
                        ],
                        'en' => [
                            'Cluster TLS: internal validation hardened with CA/pinning support for node-to-node connections',
                            'Cluster health checks: improved diagnostics for missing heartbeat with clearer panel and log messages',
                            'Monitoring: optimized initial /monitor load to reduce latency on large historical datasets',
                            'Release ops: simplified versioning flow to publish version/tag to Git with a single script',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'File operations: eliminado uso residual de eval en rutas sensibles para reducir superficie de riesgo',
                            'Cluster sync: corregidos falsos positivos de "Master caido" causados por validacion TLS inconsistente entre nodos',
                            'Login UX: textos de acceso ajustados para evitar confusion en instalaciones nuevas',
                        ],
                        'en' => [
                            'File operations: removed residual eval usage in sensitive paths to reduce risk surface',
                            'Cluster sync: fixed false "Master down" positives caused by inconsistent TLS validation between nodes',
                            'Login UX: access text adjusted to reduce confusion in fresh installations',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.57',
                'date' => '2026-04-03',
                'badge' => 'success',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Federation: migrar subdominio entre masters — Boton en la pagina del subdominio para migrar archivos y BD a otro master federado usando SSH keys (sin credenciales manuales)',
                            'Databases: usuario personalizado al crear BD — Campo opcional para definir nombre de usuario propio en vez del auto-generado',
                        ],
                        'en' => [
                            'Federation: migrate subdomain between masters — Button on subdomain page to migrate files and DB to another federated master using SSH keys (no manual credentials)',
                            'Databases: custom username on DB creation — Optional field to define custom username instead of auto-generated',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Health: paquetes PHP permitidos — Las extensiones PHP (php8.3-sqlite3, php8.3-bcmath, etc.) ahora se pueden instalar desde el panel sin error "paquete no permitido"',
                            'Health: binarios nuevos permitidos — nodejs, npm, composer, sshpass, tar, unzip ahora en la lista de paquetes instalables',
                        ],
                        'en' => [
                            'Health: PHP packages allowed — PHP extensions (php8.3-sqlite3, php8.3-bcmath, etc.) can now be installed from panel without "package not allowed" error',
                            'Health: new binaries allowed — nodejs, npm, composer, sshpass, tar, unzip now in installable packages list',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.56',
                'date' => '2026-04-03',
                'badge' => 'danger',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Hosting Type: 3 modos (PHP/SPA/Static) — Configura como Caddy sirve cada hosting: PHP (index.php), SPA (index.html para React/Vue/Angular) o Static (file_server puro)',
                            'Hosting Type: auto-deteccion — El panel analiza el document root y sugiere el tipo correcto (detecta React, Laravel, WordPress, HTML estatico)',
                            'Hosting Type: por subdominio — Cada subdominio puede tener su propio tipo independiente del dominio principal (ej: factubase.com=SPA, api.factubase.com=PHP)',
                            'Hosting Type: modal de confirmacion — Cambiar el tipo requiere confirmacion con descripcion del cambio',
                            'Migracion: Opcion 4 Subdominio Individual — Migra archivos + BD de un subdominio especifico via SSH en un solo paso',
                            'Migracion subdomain: auto-deteccion BD — Lee .env del servidor remoto, detecta credenciales MySQL/PostgreSQL, crea BD local y actualiza .env',
                            'Migracion subdomain: selector de scope — Elige migrar archivos + BD, solo archivos o solo BD',
                            'Health: PHP extensions — Añadidos sqlite3, zip, gd, xml, bcmath. Boton de instalacion para extensiones faltantes',
                            'Health: build tools — Añadidos node, npm, composer, sshpass, tar, unzip con botones de instalacion',
                        ],
                        'en' => [
                            'Hosting Type: 3 modes (PHP/SPA/Static) — Configure how Caddy serves each hosting: PHP (index.php), SPA (index.html for React/Vue/Angular) or Static (pure file_server)',
                            'Hosting Type: auto-detection — Panel analyzes document root and suggests correct type (detects React, Laravel, WordPress, static HTML)',
                            'Hosting Type: per subdomain — Each subdomain can have its own type independent of main domain (e.g. factubase.com=SPA, api.factubase.com=PHP)',
                            'Hosting Type: confirmation modal — Changing type requires confirmation with change description',
                            'Migration: Option 4 Individual Subdomain — Migrate files + DB of a specific subdomain via SSH in one step',
                            'Migration subdomain: auto-detect DB — Reads .env from remote server, detects MySQL/PostgreSQL credentials, creates local DB and updates .env',
                            'Migration subdomain: scope selector — Choose to migrate files + DB, files only or DB only',
                            'Health: PHP extensions — Added sqlite3, zip, gd, xml, bcmath. Install button for missing extensions',
                            'Health: build tools — Added node, npm, composer, sshpass, tar, unzip with install buttons',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Federation: hosting_type en migracion — El tipo de hosting (PHP/SPA/Static) se transfiere al destino durante la migracion federation',
                            'Federation: subdominios con tipo — Los subdominios migrados conservan su hosting_type individual y se crean con la ruta Caddy correcta',
                            'SubdomainService: auto-deteccion al crear — Al crear un subdominio, el tipo se auto-detecta basandose en el contenido del document root',
                            'SystemService: buildCaddySubroutes — Refactorizado para generar rutas Caddy segun el tipo (eliminado codigo duplicado entre addCaddyRoute y rebuildCaddyRouteWithAliases)',
                        ],
                        'en' => [
                            'Federation: hosting_type in migration — Hosting type (PHP/SPA/Static) is transferred to destination during federation migration',
                            'Federation: subdomains with type — Migrated subdomains preserve their individual hosting_type and are created with correct Caddy route',
                            'SubdomainService: auto-detect on creation — When creating a subdomain, type is auto-detected based on document root contents',
                            'SystemService: buildCaddySubroutes — Refactored to generate Caddy routes based on type (removed duplicate code between addCaddyRoute and rebuildCaddyRouteWithAliases)',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.55',
                'date' => '2026-04-03',
                'badge' => 'danger',
                'changes' => [
                    'new' => [
                        'es' => [
                            'PostgreSQL SSL: activar/desactivar desde Settings > Seguridad — Genera certificado auto-firmado, modifica postgresql.conf, reinicia PG. Opcion de actualizar DB_SSLMODE en todos los .env',
                            'Databases: card interactiva en cuenta — Pulsar sobre una BD abre modal con info de conexion (host, puerto, tipo) y formulario para cambiar usuario/password con verificacion de admin',
                            'Databases: crear BD desde cuenta — Boton "Nueva BD" con selector MySQL/PostgreSQL, nombre con prefijo automatico, password auto-generada',
                            'Migration DB: modal de credenciales — Despues de migrar BD, modal SweetAlert que no se cierra hasta pulsar "Ya la he copiado". Muestra DB name, usuario, tipo y password con boton copiar',
                            'Migration DB: selector de subdominio — Dropdown para elegir de que subdominio migrar la BD. Auto-rellena la ruta remota y actualiza el .env del subdominio local correcto',
                            'Dashboard: card Hosting Accounts clickable — La card del dashboard enlaza directamente a /accounts',
                        ],
                        'en' => [
                            'PostgreSQL SSL: enable/disable from Settings > Security — Generates self-signed cert, modifies postgresql.conf, restarts PG. Option to update DB_SSLMODE in all .env files',
                            'Databases: interactive card in account — Click a DB opens modal with connection info (host, port, type) and form to change user/password with admin verification',
                            'Databases: create DB from account — "New DB" button with MySQL/PostgreSQL selector, auto-prefixed name, auto-generated password',
                            'Migration DB: credentials modal — After DB migration, SweetAlert modal that stays until "I already copied it". Shows DB name, user, type and password with copy button',
                            'Migration DB: subdomain selector — Dropdown to choose which subdomain DB to migrate. Auto-fills remote path and updates the correct local subdomain .env',
                            'Dashboard: clickable Hosting Accounts card — Dashboard card links directly to /accounts',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'PostgreSQL ownership: REASSIGN OWNED tras migracion — Las tablas importadas con pg_dump ahora se reasignan al usuario de la app (antes quedaban como owner postgres)',
                            'PostgreSQL credenciales: comillas correctas — ALTER USER usa comillas dobles para identificadores y simples para passwords (antes usaba escapeshellarg que generaba SQL invalido)',
                            'Federation: columna hosting_account_id — Corregidas queries a hosting_domain_aliases que usaban account_id inexistente (causaba error 500 en federation-migrate)',
                            'Migration DB: redireccion post-error — Los errores al editar credenciales redirigen a la pagina de origen (/accounts/X) en vez de /databases',
                            'Migration DB: .env del subdominio — Ahora actualiza el .env correcto del subdominio seleccionado, no el del dominio principal',
                            'Migration DB: DB_SSLMODE — Para PostgreSQL migrado, cambia DB_SSLMODE=require a prefer (conexion local no necesita SSL obligatorio)',
                            'Backups create: dark theme completo — Switches, inputs time, input-group-text e iconos con colores del dark theme (antes se veian negros)',
                            'Migration Step 3: titulo PostgreSQL — Card dice "MySQL / PostgreSQL" en vez de solo "MySQL". Texto de proceso actualizado',
                            'Migration Step 3: memoria de collapse — La card desplegada se mantiene abierta al recargar pagina (localStorage)',
                            'Migration Step 3: overlay durante migracion — Spinner a pantalla completa con mensaje mientras migra BD (antes no habia feedback visual)',
                        ],
                        'en' => [
                            'PostgreSQL ownership: REASSIGN OWNED after migration — Tables imported with pg_dump now reassigned to app user (previously owned by postgres)',
                            'PostgreSQL credentials: correct quoting — ALTER USER uses double quotes for identifiers and single quotes for passwords (previously used escapeshellarg generating invalid SQL)',
                            'Federation: hosting_account_id column — Fixed queries to hosting_domain_aliases using non-existent account_id (caused 500 error in federation-migrate)',
                            'Migration DB: post-error redirect — Credential edit errors redirect to origin page (/accounts/X) instead of /databases',
                            'Migration DB: subdomain .env — Now updates the correct subdomain .env, not the main domain one',
                            'Migration DB: DB_SSLMODE — For migrated PostgreSQL, changes DB_SSLMODE=require to prefer (local connection does not need mandatory SSL)',
                            'Backups create: full dark theme — Switches, time inputs, input-group-text and icons with dark theme colors (previously appeared black)',
                            'Migration Step 3: PostgreSQL title — Card says "MySQL / PostgreSQL" instead of just "MySQL". Process text updated',
                            'Migration Step 3: collapse memory — Expanded card stays open on page reload (localStorage)',
                            'Migration Step 3: overlay during migration — Full-screen spinner with message while migrating DB (previously no visual feedback)',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.54',
                'date' => '2026-04-03',
                'badge' => 'success',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Federation Backups: peers como almacenamiento remoto — Los federation peers aparecen como destinos en transferir backup, backups remotos y auto-backup remoto',
                            'Federation Backups: selector SSH / HTTP — Al transferir a un peer, elige entre SSH (rsync, rapido) o HTTP upload (para servidores con SSH limitado como Contabo)',
                            'Federation Backups: API de backups remotos — Endpoints para listar, recibir, descargar y eliminar backups en peers federados',
                            'Federation Backups: recepcion HTTP — Nuevo endpoint receive-upload para recibir backups via multipart POST cuando SSH no esta disponible',
                            'Federation Migration: selector de subdominios — Checkboxes para elegir que subdominios y aliases incluir en la migracion/clonacion',
                            'Federation Migration: Caddy routes para subdominios — El paso FINALIZE ahora crea rutas Caddy individuales para cada subdominio y alias migrado',
                        ],
                        'en' => [
                            'Federation Backups: peers as remote storage — Federation peers appear as destinations in backup transfer, remote backups and auto-backup remote',
                            'Federation Backups: SSH / HTTP selector — When transferring to a peer, choose between SSH (rsync, fast) or HTTP upload (for servers with limited SSH like Contabo)',
                            'Federation Backups: remote backup API — Endpoints to list, receive, download and delete backups on federated peers',
                            'Federation Backups: HTTP receive — New receive-upload endpoint to receive backups via multipart POST when SSH is unavailable',
                            'Federation Migration: subdomain selector — Checkboxes to choose which subdomains and aliases to include in migration/cloning',
                            'Federation Migration: Caddy routes for subdomains — FINALIZE step now creates individual Caddy routes for each migrated subdomain and alias',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Backups UI: selectores agrupados — Los selectores de nodo remoto agrupan Cluster Nodes y Federation Peers con etiquetas visuales',
                            'Auto-backup: destino federation — La configuracion de auto-backup remoto ahora permite seleccionar federation peers ademas de cluster nodes',
                        ],
                        'en' => [
                            'Backups UI: grouped selectors — Remote node selectors group Cluster Nodes and Federation Peers with visual labels',
                            'Auto-backup: federation destination — Auto-backup remote configuration now allows selecting federation peers in addition to cluster nodes',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.53',
                'date' => '2026-04-03',
                'badge' => 'success',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Federation Clone: Actualizar clon — Sincronizacion incremental (archivos y/o BD) sin borrar datos extra en destino. Selector de scope: solo archivos, solo BD, o ambos',
                            'Federation Clone: Re-clonar — Elimina completamente el hosting en destino y recrea desde cero. Limpieza verificada antes del nuevo clon',
                            'Federation Clone: Promover clon a produccion — Convierte un clon en el hosting activo con cambio de DNS (auto/manual), grace period y verificacion obligatoria',
                            'Federation Clone: UI de gestion — Card "Clones en otros servidores" en la pagina de cuenta con botones Actualizar, Re-clonar, Promover',
                            'Federation Clone: modal de confirmacion con contrasenya — Cada accion requiere contrasenya del admin, con descripcion detallada de lo que va a pasar',
                            'Federation Clone: warning de clon antiguo — Badge de antiguedad (>24h) en la lista de clones. Warning destacado en modal de Promover si el clon esta desactualizado',
                            'Federation Clone: sync obligatorio en promote antiguo — Si el clon tiene >24h, el checkbox "Sincronizar antes de promover" se fuerza activado (no se puede desmarcar)',
                            'Federation Clone: warning de incompatibilidad — Al seleccionar "Solo archivos" o "Solo BD" muestra aviso de posibles problemas de compatibilidad codigo/esquema',
                        ],
                        'en' => [
                            'Federation Clone: Update clone — Incremental sync (files and/or DB) without deleting extra data on destination. Scope selector: files only, DB only, or both',
                            'Federation Clone: Force re-clone — Completely deletes hosting on destination and recreates from scratch. Verified cleanup before new clone',
                            'Federation Clone: Promote clone to production — Converts a clone into the active hosting with DNS change (auto/manual), grace period and mandatory verification',
                            'Federation Clone: Management UI — "Clones on other servers" card on account page with Update, Re-clone, Promote buttons',
                            'Federation Clone: Confirmation modal with password — Each action requires admin password, with detailed description of what will happen',
                            'Federation Clone: Stale clone warning — Age badge (>24h) on clone list. Highlighted warning in Promote modal if clone is outdated',
                            'Federation Clone: Mandatory sync on stale promote — If clone is >24h old, "Sync before promoting" checkbox is forced on (cannot be unchecked)',
                            'Federation Clone: Incompatibility warning — When selecting "Files only" or "DB only" shows warning about potential code/schema compatibility issues',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Federation: partial unique index — Previene race condition en migraciones duplicadas a nivel de BD',
                            'Federation: cleanup worker respeta mode=clone — Nunca limpia archivos de origen en clones (regla explicita, no accidental)',
                            'Federation: promote siempre verifica — VERIFY obligatorio antes de DNS switch, incluso sin sync previo',
                            'Federation: paginas maintenance/read-only con dark theme — Diseyo responsive, mensajes claros, consistente con el panel',
                            'Federation: FPM drain configurable (30s) — Constante ajustable para esperar a conexiones en vuelo antes de freeze',
                            'Federation: metricas por paso — Duracion, bytes transferidos, velocidad rsync. Resumen al completar migracion',
                            'Federation: alert dark theme — Warning "No hay peers" con estilo consistente (sin fondo crema Bootstrap)',
                        ],
                        'en' => [
                            'Federation: partial unique index — Prevents race condition on duplicate migrations at DB level',
                            'Federation: cleanup worker respects mode=clone — Never cleans origin files for clones (explicit rule, not accidental)',
                            'Federation: promote always verifies — VERIFY mandatory before DNS switch, even without prior sync',
                            'Federation: maintenance/read-only pages with dark theme — Responsive design, clear messages, consistent with panel',
                            'Federation: configurable FPM drain (30s) — Adjustable constant for waiting on in-flight connections before freeze',
                            'Federation: per-step metrics — Duration, bytes transferred, rsync speed. Summary on migration completion',
                            'Federation: dark theme alert — "No peers" warning with consistent styling (no Bootstrap cream background)',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.52',
                'date' => '2026-04-03',
                'badge' => 'danger',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Federation: sistema de migracion Master-to-Master — Migra hostings completos entre servidores federados con maquina de estados de 11 pasos, retry automatico, pause/resume y rollback completo',
                            'Federation: gestion de peers — Settings > Federation para agregar, testar y gestionar paneles remotos. Handshake bidireccional automatico con intercambio de SSH keys',
                            'Federation: codigo de emparejamiento — Genera un codigo temporal en un panel, pegalo en otro y se conectan automaticamente. Sin copiar tokens ni configurar SSH manualmente',
                            'Federation: modo clon — Copia un hosting a otro servidor sin mover DNS ni limpiar origen. Ideal para staging o pre-migracion',
                            'Federation: modo dry-run — Valida conflictos (dominio, UID, disco) sin ejecutar la migracion real',
                            'Federation: selector DNS automatico/manual — Elige entre cambio via Cloudflare API o manual. Si Cloudflare falla, no bloquea la migracion',
                            'Federation: read-only real durante grace period — FPM parado, Caddy bloquea PHP y POST/PUT/DELETE. Solo sirve archivos estaticos. Zero escrituras garantizadas',
                            'Federation: drain de conexiones FPM — Antes de congelar, espera hasta 30s a que las conexiones activas terminen. Despues mata FPM',
                            'Federation: sync de slaves automatico — Al completar la migracion, el destino encola sync hacia sus slaves (obelix/filemon) exactamente como un hosting nuevo',
                            'Federation: pause-sync hard-stop — Pausa la replicacion hacia slaves durante la migracion: flag + exclusion rsync + reload lsyncd. Auto-expira en 2h',
                            'Federation: worker de migraciones — Cron cada minuto: resume migraciones huerfanas tras reinicio, libera locks muertos, completa grace periods, monitoriza DNS manual',
                            'Federation: cleanup worker — Cron horario: elimina archivos del origen 48h despues de migracion completada',
                            'Federation: metricas por paso — Duracion, bytes transferidos, velocidad rsync. Resumen total al completar (tiempo, MB, step timings)',
                            'Federation: verificacion multi-capa — HTTP 200 via HTTPS/SNI, PHP funciona, cada BD responde SELECT 1, ownership correcto, assets estaticos presentes',
                            'Federation: paginas maintenance/read-only con estilo — Dark theme, responsive, mensajes claros en vez de HTML plano',
                            'Federation: aprobacion manual de peers — Handshakes remotos crean peers en estado pending_approval. El admin debe aprobar antes de usar',
                        ],
                        'en' => [
                            'Federation: Master-to-Master migration system — Migrate complete hostings between federated servers with 11-step state machine, auto retry, pause/resume and full rollback',
                            'Federation: peer management — Settings > Federation to add, test and manage remote panels. Automatic bidirectional handshake with SSH key exchange',
                            'Federation: pairing code — Generate a temporary code on one panel, paste it on another and they auto-connect. No manual token copying or SSH configuration',
                            'Federation: clone mode — Copy a hosting to another server without moving DNS or cleaning origin. Ideal for staging or pre-migration testing',
                            'Federation: dry-run mode — Validate conflicts (domain, UID, disk) without executing the actual migration',
                            'Federation: automatic/manual DNS selector — Choose between Cloudflare API or manual DNS change. If Cloudflare fails, migration continues',
                            'Federation: real read-only during grace period — FPM stopped, Caddy blocks PHP and POST/PUT/DELETE. Only serves static files. Zero writes guaranteed',
                            'Federation: FPM connection draining — Before freezing, waits up to 30s for active connections to finish. Then kills FPM',
                            'Federation: automatic slave sync — On migration completion, destination enqueues sync to its slaves (obelix/filemon) just like a new hosting',
                            'Federation: hard-stop pause-sync — Pauses slave replication during migration: flag + rsync exclusion + lsyncd reload. Auto-expires in 2h',
                            'Federation: migration worker — Cron every minute: resumes orphaned migrations after restart, releases stale locks, completes grace periods, monitors manual DNS',
                            'Federation: cleanup worker — Hourly cron: deletes origin files 48h after completed migration',
                            'Federation: per-step metrics — Duration, bytes transferred, rsync speed. Total summary on completion (time, MB, step timings)',
                            'Federation: multi-layer verification — HTTP 200 via HTTPS/SNI, PHP works, each DB responds SELECT 1, correct ownership, static assets present',
                            'Federation: styled maintenance/read-only pages — Dark theme, responsive, clear messages instead of plain HTML',
                            'Federation: manual peer approval — Remote handshakes create peers in pending_approval state. Admin must approve before use',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'API Auth: soporte federation — ApiAuthMiddleware ahora valida tokens de federation_peers ademas de cluster_nodes',
                            'Health: cron federation — musedock-federation aparece en System Health como cron requerido con boton de reparacion',
                            'Race condition: unique index — Partial unique index impide crear dos migraciones activas para el mismo hosting (proteccion a nivel de BD)',
                        ],
                        'en' => [
                            'API Auth: federation support — ApiAuthMiddleware now validates federation_peers tokens in addition to cluster_nodes',
                            'Health: federation cron — musedock-federation appears in System Health as required cron with repair button',
                            'Race condition: unique index — Partial unique index prevents creating two active migrations for the same hosting (DB-level protection)',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.51',
                'date' => '2026-04-03',
                'badge' => 'warning',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Firewall: reglas iptables manuales visibles — Muestra reglas añadidas fuera de UFW que antes eran invisibles. Indica que se procesan antes que UFW y pueden anularlas',
                            'Firewall: auditoria de puertos sensibles — Detecta SSH, panel (8444), portal (8446), MySQL, PostgreSQL y Redis abiertos a todo internet con alertas de severidad',
                        ],
                        'en' => [
                            'Firewall: manual iptables rules visible — Shows rules added outside UFW that were previously invisible. Indicates they are processed before UFW and can override it',
                            'Firewall: sensitive port audit — Detects SSH, panel (8444), portal (8446), MySQL, PostgreSQL and Redis open to the internet with severity alerts',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.50',
                'date' => '2026-04-03',
                'badge' => 'success',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Fail2Ban: boton "Configurar Jails" — Cuando no hay jails activos, un boton configura automaticamente los 3 jails (panel, portal, WordPress), crea logs, configura Caddy y reinicia fail2ban',
                        ],
                        'en' => [
                            'Fail2Ban: "Setup Jails" button — When no jails are active, a button auto-configures all 3 jails (panel, portal, WordPress), creates logs, configures Caddy and restarts fail2ban',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.49',
                'date' => '2026-04-03',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Fail2Ban instalable desde web — Boton "Instalar Fail2Ban" en Settings con confirmacion, spinner de progreso, instalacion de paquete + configs + jails automaticos',
                            'Health: instalar binarios faltantes — Boton de descarga junto a cada binario "Not found" que instala el paquete via apt con spinner AJAX',
                        ],
                        'en' => [
                            'Fail2Ban installable from web — "Install Fail2Ban" button in Settings with confirmation, progress spinner, auto package + configs + jails setup',
                            'Health: install missing binaries — Download button next to each "Not found" binary that installs the package via apt with AJAX spinner',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'WireGuard: spinner de progreso — El boton "Instalar WireGuard" muestra spinner "Instalando..." mientras se instala',
                            'Health: spinner en reparaciones — Botones de reparar cron, fix timezone y reparar BD ahora muestran spinner durante la operacion',
                        ],
                        'en' => [
                            'WireGuard: progress spinner — "Install WireGuard" button shows spinner while installing',
                            'Health: spinner on repairs — Repair cron, fix timezone and repair DB buttons now show spinner during operation',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.48',
                'date' => '2026-04-03',
                'badge' => 'danger',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Boton "Reparar BD" en Settings → Health — Re-ejecuta schema.sql y migraciones pendientes. Crea tablas faltantes sin tocar datos existentes. Soluciona errores 500 por tablas inexistentes',
                        ],
                        'en' => [
                            '"Repair DB" button in Settings → Health — Re-runs schema.sql and pending migrations. Creates missing tables without touching existing data. Fixes 500 errors from missing tables',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'schema.sql ahora contiene TODAS las tablas del sistema — 15 tablas añadidas que solo existian en migraciones (hosting_web_stats, mail_*, monitor_*, replication_*, proxy_routes, database_backups, file_audit_logs, hosting_domain_aliases). Instalaciones nuevas nunca tendran tablas faltantes',
                            'Monitor: notificaciones email/telegram desactivadas por defecto — Evita errores en instalaciones nuevas sin SMTP/Telegram configurado',
                        ],
                        'en' => [
                            'schema.sql now contains ALL system tables — 15 tables added that only existed in migrations. Fresh installs will never have missing tables',
                            'Monitor: email/telegram notifications disabled by default — Prevents errors on fresh installs without SMTP/Telegram configured',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.47',
                'date' => '2026-04-03',
                'badge' => 'success',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Hostname del servidor en el sidebar — Muestra el nombre del servidor debajo del logo y encima de la version, util para distinguir master de slave',
                            'Boton cerrar aviso de Cloudflare — El aviso de token SSL se puede cerrar desde el dashboard. El estado se guarda en panel_settings y no vuelve a aparecer',
                        ],
                        'en' => [
                            'Server hostname in sidebar — Shows server name below logo and above version, useful to distinguish master from slave',
                            'Dismiss Cloudflare warning button — SSL token warning can be closed from dashboard. State saved in panel_settings and does not reappear',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Version del panel ya no esta hardcoded — PANEL_VERSION se lee de config/panel.php en vez de estar duplicada en index.php',
                        ],
                        'en' => [
                            'Panel version no longer hardcoded — PANEL_VERSION reads from config/panel.php instead of being duplicated in index.php',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.46',
                'date' => '2026-04-03',
                'badge' => 'success',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'schema.sql incluye todas las tablas — hosting_subdomains, hosting_bandwidth (con columna ts), hosting_bandwidth_hourly y hosting_subdomain_bandwidth ahora se crean en instalaciones frescas sin depender de migraciones',
                            'Instalaciones en servidores nuevos no fallan en /accounts — Todas las tablas referenciadas por BandwidthService existen desde el schema inicial',
                        ],
                        'en' => [
                            'schema.sql includes all tables — hosting_subdomains, hosting_bandwidth (with ts column), hosting_bandwidth_hourly and hosting_subdomain_bandwidth now created on fresh installs without depending on migrations',
                            'Fresh server installs no longer fail on /accounts — All tables referenced by BandwidthService exist from the initial schema',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Pagina de Import 10x mas rapida — El calculo de disco usa timeout de 3 segundos en vez de du sin limite. Directorios grandes no bloquean la carga',
                        ],
                        'en' => [
                            'Import page 10x faster — Disk calculation uses 3-second timeout instead of unlimited du. Large directories no longer block page load',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.45',
                'date' => '2026-04-03',
                'badge' => 'success',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Error "relation servers does not exist" en /setup — La tabla servers se creaba despues de hosting_accounts que la referencia. Reordenado schema.sql para crear servers antes',
                            'Deteccion de firewall mejorada — iptables con policy DROP ahora se detecta correctamente aunque UFW este instalado pero inactivo. Ya no dice "sin firewall" cuando hay reglas iptables activas',
                        ],
                        'en' => [
                            'Error "relation servers does not exist" on /setup — servers table was created after hosting_accounts which references it. Reordered schema.sql to create servers first',
                            'Improved firewall detection — iptables with DROP policy now correctly detected even when UFW is installed but inactive. No longer says "no firewall" when active iptables rules exist',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Portal removido de la instalacion principal — El portal de clientes es un modulo separado de pago, ya no se ofrece durante la instalacion del panel',
                        ],
                        'en' => [
                            'Portal removed from main installer — Customer portal is a separate paid module, no longer offered during panel installation',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.44',
                'date' => '2026-04-03',
                'badge' => 'success',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Deteccion de "admin off" en Caddyfile — El instalador detecta y reemplaza automaticamente "admin off" por "admin localhost:2019" para que la API funcione',
                            'Limpieza de autosave.json corrupto — Si el autosave tiene admin:disabled (de un Caddy pre-existente con admin off), se elimina antes de arrancar Caddy con --resume',
                            'Dominios del Caddyfile excluidos de migracion — Si Caddy ya tiene un dominio configurado en el Caddyfile, no se ofrece migrarlo desde Nginx/Apache (evita duplicados innecesarios)',
                        ],
                        'en' => [
                            'Detect "admin off" in Caddyfile — Installer auto-detects and replaces "admin off" with "admin localhost:2019" so the API works',
                            'Stale autosave.json cleanup — If autosave has admin:disabled (from pre-existing Caddy with admin off), it is deleted before starting Caddy with --resume',
                            'Caddyfile domains excluded from migration — If Caddy already has a domain in the Caddyfile, it is not offered for migration from Nginx/Apache (avoids unnecessary duplicates)',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Todas las llamadas curl al API de Caddy usan 127.0.0.1 en vez de localhost — Evita fallos en servidores con IPv6 deshabilitado donde localhost resuelve a ::1',
                            'Verificacion de API con reintentos — Si Caddy tarda en arrancar, el instalador reintenta 2 veces antes de continuar',
                            'Deduplicacion completa en migracion Nginx/Apache — Tres niveles: recoleccion, JSON y Caddy API',
                        ],
                        'en' => [
                            'All Caddy API curl calls use 127.0.0.1 instead of localhost — Prevents failures on servers with IPv6 disabled where localhost resolves to ::1',
                            'API verification with retries — If Caddy takes time to start, installer retries twice before continuing',
                            'Full deduplication in Nginx/Apache migration — Three levels: collection, JSON and Caddy API',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.42',
                'date' => '2026-04-03',
                'badge' => 'success',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Firewall interactivo en el instalador — Al finalizar la instalacion, pregunta si configurar restriccion de IP para el puerto del panel. Detecta automaticamente UFW activo, UFW inactivo, iptables o sin firewall, e instala UFW si no hay ninguno',
                            'Doble capa de seguridad — Aplica reglas de firewall (UFW o iptables) Y actualiza ALLOWED_IPS en .env simultaneamente',
                            'Deteccion temprana de Caddy — El instalador ahora informa si Caddy ya esta corriendo en 80/443 antes de detectar Nginx/Apache, explicando por que no estan en esos puertos',
                        ],
                        'en' => [
                            'Interactive firewall in installer — After installation, prompts to configure IP restriction for the panel port. Auto-detects active UFW, inactive UFW, iptables, or no firewall, and installs UFW if none found',
                            'Double security layer — Applies firewall rules (UFW or iptables) AND updates ALLOWED_IPS in .env simultaneously',
                            'Early Caddy detection — Installer now reports if Caddy is already running on 80/443 before detecting Nginx/Apache, explaining why they are not on those ports',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Mensajes de Nginx/Apache mejorados — Cuando no escuchan en 80/443 porque Caddy ya los ocupa, el instalador lo explica en vez de decir solo "sin conflicto"',
                        ],
                        'en' => [
                            'Improved Nginx/Apache messages — When not listening on 80/443 because Caddy owns them, installer explains why instead of just saying "no conflict"',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.41',
                'date' => '2026-04-03',
                'badge' => 'warning',
                'changes' => [
                    'improved' => [
                        'es' => [
                            'Crons escalonados — Todos los crons del panel, CMS y servicios arrancan en segundos/minutos distintos para evitar picos de CPU al 100% (thundering herd). Aplicado automaticamente via update.sh',
                            'Monitor CPU real — El sample de CPU captura la realidad del sistema sin sleep aleatorio ni auto-medicion. Picos reales registrados tal como son',
                            'update.sh automatiza escalonamiento — Al actualizar, los crons se reescriben con offsets: cluster +5s, failover +10s, filesync +15s, bandwidth +20s, backup :02, CMS crons +3/+8 min',
                            'du cada 5 min — El calculo de disco solo corre cada 5 minutos en vez de cada 30 segundos, reduciendo picos de CPU',
                        ],
                        'en' => [
                            'Staggered crons — All panel, CMS and service crons start at different seconds/minutes to avoid 100% CPU spikes (thundering herd). Auto-applied via update.sh',
                            'Real CPU monitoring — CPU sample captures true system state without random sleep or self-measurement inflation',
                            'update.sh automates staggering — On update, crons auto-rewritten with offsets: cluster +5s, failover +10s, filesync +15s, bandwidth +20s, backup :02, CMS crons +3/+8 min',
                            'du every 5 min — Disk usage calculation runs every 5 min instead of 30s, reducing CPU peaks',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.40',
                'date' => '2026-04-03',
                'badge' => 'danger',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Migracion automatica de Nginx/Apache a Caddy — El instalador parsea sites-enabled, extrae dominio, document root, PHP y usuario, y crea las rutas Caddy automaticamente',
                            'Migracion de Apache — Mismo flujo que Nginx: parsea VirtualHosts, extrae ServerName, DocumentRoot y socket FPM',
                            'Import crea ruta Caddy automaticamente — Al importar un hosting sin ruta Caddy, se crea via API sin intervencion manual',
                            'Descubrimiento de sitios desde rutas Caddy — /accounts/import ahora detecta sitios migrados que estan fuera de /var/www/vhosts/ escaneando las rutas activas de Caddy',
                        ],
                        'en' => [
                            'Automatic Nginx/Apache to Caddy migration — Installer parses sites-enabled, extracts domain, document root, PHP and user, and creates Caddy routes automatically',
                            'Apache migration — Same flow as Nginx: parses VirtualHosts, extracts ServerName, DocumentRoot and FPM socket',
                            'Import auto-creates Caddy route — When importing a hosting without a Caddy route, it is created via API without manual intervention',
                            'Site discovery from Caddy routes — /accounts/import now detects migrated sites outside /var/www/vhosts/ by scanning active Caddy routes',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Import preserva rutas originales — Respeta el document root original del sitio (httpdocs, public, html, o cualquier ruta personalizada) sin mover archivos',
                            'UI de import muestra origen — Badge "desde Caddy" para sitios descubiertos via rutas Caddy vs directorio vhosts',
                        ],
                        'en' => [
                            'Import preserves original paths — Respects the original document root (httpdocs, public, html, or any custom path) without moving files',
                            'Import UI shows source — "from Caddy" badge for sites discovered via Caddy routes vs vhosts directory',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.39',
                'date' => '2026-04-03',
                'badge' => 'success',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Web Stats por hosting — Pagina de estadisticas tipo AWStats con top paginas, IPs, paises, referrers, navegadores, bots, codigos HTTP y metodos',
                            'Visitantes unicos por dia — Grafica de barras con selector Hoy/7d/30d/1 ano',
                            'Navegadores y Bots separados — Tablas independientes con porcentaje y clasificacion automatica (Googlebot, AhrefsBot, Chrome, Safari...)',
                            'Referrers con link real — Click en el referrer abre la URL original. Filtrado automatico de self-referrals y panel (detecta hostname del servidor dinamicamente)',
                            'Bandwidth IN (uploads) — bytes_read del log de Caddy ahora se registra como bytes_in. Muestra IN + OUT en Account Details y graficas',
                            'IP real del visitante — Usa Cf-Connecting-Ip (Cloudflare proxy), X-Forwarded-For, o remote_ip (directo). Compatible con dominios con y sin proxy',
                            'Boton Stats en listado de hostings — Acceso directo a las estadisticas desde /accounts',
                            'Fail2Ban: boton Desactivar por jail — Permite desactivar temporalmente la proteccion WordPress u otros jails',
                            'Fail2Ban: modal de IPs baneadas — Click en el numero de IPs baneadas abre modal con opciones de desbanear o añadir a whitelist',
                            'Fail2Ban: info de configuracion visible — Cada jail muestra max intentos, ventana y duracion del ban',
                        ],
                        'en' => [
                            'Web Stats per hosting — AWStats-like page with top pages, IPs, countries, referrers, browsers, bots, HTTP codes and methods',
                            'Unique visitors per day — Bar chart with Today/7d/30d/1y selector',
                            'Browsers and Bots separated — Independent tables with percentage and auto-classification',
                            'Referrers with real link — Click opens original URL. Auto-filters self-referrals and panel (detects server hostname dynamically)',
                            'Bandwidth IN (uploads) — bytes_read from Caddy log now recorded as bytes_in. Shows IN + OUT in Account Details and charts',
                            'Real visitor IP — Uses Cf-Connecting-Ip (Cloudflare proxy), X-Forwarded-For, or remote_ip (direct)',
                            'Stats button in hosting list — Direct access to stats from /accounts',
                            'Fail2Ban: disable button per jail — Temporarily disable WordPress protection or other jails',
                            'Fail2Ban: banned IPs modal — Click banned count opens modal with unban and whitelist options',
                            'Fail2Ban: config info visible — Each jail shows max retries, find time and ban duration',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Fail2Ban WordPress: nombres amigables — Muestra "WordPress Sites" en vez del nombre tecnico del jail',
                        ],
                        'en' => [
                            'Fail2Ban WordPress: friendly names — Shows "WordPress Sites" instead of technical jail name',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Fail2Ban WordPress: IP de Cloudflare — El filtro ahora usa Cf-Connecting-Ip (IP real) en vez de client_ip (IP de Cloudflare). Antes baneaba IPs de Cloudflare bloqueando a todos los visitantes del edge node',
                            'CPU collector: auto-medicion — El sample de CPU ahora se toma antes de cualquier trabajo del collector para no inflarse a si mismo. Picos de CPU en graficas ahora reflejan el uso real del sistema',
                            'du cada 5 min en vez de 30s — Reduce drasticamente los picos de CPU del collector',
                        ],
                        'en' => [
                            'Fail2Ban WordPress: Cloudflare IP — Filter now uses Cf-Connecting-Ip (real IP) instead of client_ip (Cloudflare IP). Previously banned Cloudflare IPs blocking all visitors',
                            'CPU collector: self-measurement — CPU sample now taken before any collector work to avoid inflating itself',
                            'du every 5 min instead of 30s — Drastically reduces collector CPU peaks',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.38',
                'date' => '2026-04-02',
                'badge' => 'success',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Ancho de banda por hosting — Parseo automatico de logs Caddy cada 10 min, acumulado por cuenta y dia en base de datos. Los datos persisten aunque se borren/roten los logs',
                            'Ancho de banda por subdominio — Trafico individual por subdominio (api.factubase.com, portal.factubase.com, etc.) visible en el acordeon del listado',
                            'Columna BW en listado de hostings — Consumo del mes actual de cada hosting',
                            'Grafica de ancho de banda en Account Details — Chart.js con barras de trafico + linea de requests, selector 30d / 12m / Anual',
                            'Bandwidth en Account Details — Fila con bytes y requests del mes junto a Disk Usage',
                            'Totales globales en listado — Suma total de disco y ancho de banda de todos los hostings en la barra superior',
                            'Columnas ordenables — Click en Domain, Customer, User, PHP, Disk, BW, Status, Created para ordenar ascendente/descendente. Los subdominios se mueven con su dominio padre',
                            'Dashboard cards en tiempo real — CPU, RAM y Disco se actualizan cada 3s via /monitor/api/realtime',
                            'Dashboard modal de disco — Click en la card de Disk abre detalle con filesystem, inodes, top 10 directorios',
                        ],
                        'en' => [
                            'Bandwidth per hosting — Automatic Caddy log parsing every 10 min, aggregated per account per day in database. Data persists even if logs are rotated/deleted',
                            'Bandwidth per subdomain — Individual traffic per subdomain visible in the accordion listing',
                            'BW column in hosting list — Current month consumption per hosting',
                            'Bandwidth chart in Account Details — Chart.js with traffic bars + request line, 30d / 12m / Yearly selector',
                            'Bandwidth in Account Details — Row with bytes and requests next to Disk Usage',
                            'Global totals in listing — Total disk and bandwidth sum across all hostings in the top bar',
                            'Sortable columns — Click Domain, Customer, User, PHP, Disk, BW, Status, Created to sort asc/desc. Subdomain rows follow their parent',
                            'Dashboard real-time cards — CPU, RAM and Disk update every 3s via /monitor/api/realtime',
                            'Dashboard disk modal — Click Disk card for detail with filesystem, inodes, top 10 directories',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'du-throttled — Wrapper que limita du -sm al 50% de un core via SIGSTOP/SIGCONT (nunca supera ~50% CPU)',
                        ],
                        'en' => [
                            'du-throttled — Wrapper that limits du -sm to 50% of one core via SIGSTOP/SIGCONT (never exceeds ~50% CPU)',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.37',
                'date' => '2026-04-02',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Subdominios — Pagina de edicion individual con Document Root y ajustes PHP independientes (hereda del dominio principal por defecto, personalizable con .user.ini)',
                            'Subdominios — Boton suspender/activar con pagina de mantenimiento Caddy. Solo se puede eliminar un subdominio estando suspendido',
                            'Subdominios — Acordeon en el listado de Hosting Accounts: clic en el badge de subdominios despliega las filas inline',
                            'Cloudflare DNS — Seleccion masiva con checkboxes: eliminar, activar/desactivar proxy y edicion masiva (cambiar tipo, contenido, TTL, proxy) en multiples registros',
                            'Cloudflare DNS — Modal de confirmacion al hacer toggle de proxy (nube naranja) tanto en la pagina DNS como en la vista de cuenta',
                            'Cloudflare DNS — Editar y crear registros ahora en modal SweetAlert en vez de formulario inline',
                            'Monitor — Cards de CPU y RAM ahora abren el modal de procesos (igual que en Dashboard)',
                            'Monitor — Cards de red ahora abren modal con detalle: velocidad real-time, IPs, MTU, totales desde boot, errores/drops',
                            'Monitor — Cards de disco ahora abren modal con detalle: uso, filesystem, inodes, top 10 directorios mas grandes',
                            'Monitor — Todas las cards (CPU, RAM, red) se actualizan en tiempo real cada 3s con datos de /proc/stat y /proc/meminfo',
                        ],
                        'en' => [
                            'Subdomains — Individual edit page with independent Document Root and PHP settings (inherits from parent by default, customizable via .user.ini)',
                            'Subdomains — Suspend/activate button with Caddy maintenance page. Deletion only allowed when suspended',
                            'Subdomains — Accordion in Hosting Accounts list: click subdomain badge to expand inline rows',
                            'Cloudflare DNS — Bulk selection with checkboxes: delete, toggle proxy and bulk edit (change type, content, TTL, proxy) on multiple records',
                            'Cloudflare DNS — Confirmation modal when toggling proxy (orange cloud) in both DNS page and account view',
                            'Cloudflare DNS — Edit and create records now in SweetAlert modal instead of inline form',
                            'Monitor — CPU and RAM cards now open process modal (same as Dashboard)',
                            'Monitor — Network cards now open detail modal: real-time speed, IPs, MTU, totals since boot, errors/drops',
                            'Monitor — Disk cards now open detail modal: usage, filesystem, inodes, top 10 largest directories',
                            'Monitor — All cards (CPU, RAM, network) update in real-time every 3s from /proc/stat and /proc/meminfo',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'CPU real — Dashboard, Monitor y collector ahora miden CPU real desde /proc/stat (sample 500ms) en vez de aproximar con load average',
                            'RAM real — Se usa MemTotal - MemAvailable de /proc/meminfo (uso real de apps) en vez del campo "used" de free que incluye cache del kernel',
                            'du -sm con nice/ionice — El calculo de disco de todos los hostings ahora corre con prioridad minima (nice -n 19, ionice idle) para no afectar al rendimiento',
                            'Listado de cuentas — Icono de abrir sitio junto al nombre del dominio, eliminado boton duplicado en acciones',
                            'Tabla de subdominios — Document root con text-overflow ellipsis y table-layout fixed para que no desborde la card',
                            'Deteccion de estado WireGuard — Las interfaces virtuales (wg0) ahora muestran "up" correctamente en vez de "unknown"',
                        ],
                        'en' => [
                            'Real CPU — Dashboard, Monitor and collector now measure real CPU from /proc/stat (500ms sample) instead of approximating with load average',
                            'Real RAM — Uses MemTotal - MemAvailable from /proc/meminfo (real app usage) instead of "used" from free which includes kernel cache',
                            'du -sm with nice/ionice — Disk usage calculation for all hostings now runs at minimum priority (nice -n 19, ionice idle) to avoid performance impact',
                            'Account list — Open site icon next to domain name, removed duplicate button in actions column',
                            'Subdomains table — Document root with text-overflow ellipsis and table-layout fixed to prevent card overflow',
                            'WireGuard state detection — Virtual interfaces (wg0) now correctly show "up" instead of "unknown"',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Caddy route ID collision — Los subdominios ya no colisionan con la cuenta principal. IDs ahora basados en dominio (hosting-{domain}) en vez de usuario (hosting-{username}). Migradas todas las rutas existentes',
                            'Cloudflare zona duplicada — MuseDock CMS ya no crea zonas en Cuenta 2 si el dominio ya existe en Cuenta 1',
                            'Editar registro DNS — El boton de editar (lapiz) ya no falla con registros que contienen comillas (TXT, DKIM)',
                        ],
                        'en' => [
                            'Caddy route ID collision — Subdomains no longer collide with parent account. IDs now domain-based (hosting-{domain}) instead of user-based (hosting-{username}). All existing routes migrated',
                            'Cloudflare duplicate zone — MuseDock CMS no longer creates zones in Account 2 if domain already exists in Account 1',
                            'Edit DNS record — Edit button (pencil) no longer fails on records containing quotes (TXT, DKIM)',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.36',
                'date' => '2026-04-01',
                'badge' => 'danger',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Fail2Ban integrado — Proteccion contra fuerza bruta para panel admin, portal de clientes y WordPress, gestionado desde el panel sin plugins',
                            'Jail musedock-panel — Banea IPs tras 5 intentos fallidos de login al panel admin en 10 min (ban 1h)',
                            'Jail musedock-portal — Banea IPs tras 10 intentos fallidos de login al portal en 10 min (ban 30min)',
                            'Jail musedock-wordpress — Banea IPs tras 10 POSTs a wp-login.php o xmlrpc.php en 5 min (ban 1h). Automatico para todos los hostings sin plugin en WordPress',
                            'Auth logging — Intentos de login del panel y portal se escriben a /var/log/ con IP real del cliente (X-Forwarded-For tras Caddy)',
                            'Caddy access logging — Los hostings se registran automaticamente en el logger de Caddy al crear o reparar rutas',
                            'Banear IP manualmente — Nuevo boton en Settings > Fail2Ban para banear una IP en cualquier jail',
                            'Whitelist (ignoreip) — Gestion de IPs que nunca se banean, con soporte para CIDR. Boton rapido en cada IP baneada',
                            'Configs distribuidos via git — Filtros, jails y logrotate en config/fail2ban/, se instalan automaticamente con install.sh y update.sh',
                        ],
                        'en' => [
                            'Integrated Fail2Ban — Brute force protection for admin panel, customer portal and WordPress, managed from panel without plugins',
                            'musedock-panel jail — Bans IPs after 5 failed panel login attempts in 10 min (1h ban)',
                            'musedock-portal jail — Bans IPs after 10 failed portal login attempts in 10 min (30min ban)',
                            'musedock-wordpress jail — Bans IPs after 10 POSTs to wp-login.php or xmlrpc.php in 5 min (1h ban). Automatic for all hostings, no WordPress plugin needed',
                            'Auth logging — Panel and portal login attempts written to /var/log/ with real client IP (X-Forwarded-For behind Caddy)',
                            'Caddy access logging — Hostings auto-registered in Caddy logger when creating or repairing routes',
                            'Manual IP ban — New button in Settings > Fail2Ban to ban an IP in any jail',
                            'Whitelist (ignoreip) — Manage IPs that never get banned, with CIDR support. Quick button on each banned IP',
                            'Configs distributed via git — Filters, jails and logrotate in config/fail2ban/, auto-installed by install.sh and update.sh',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Portal IP siempre 127.0.0.1 — RateLimiter y auth log ahora usan la IP real del cliente en vez de la IP de Caddy',
                        ],
                        'en' => [
                            'Portal IP always 127.0.0.1 — RateLimiter and auth log now use real client IP instead of Caddy proxy IP',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.35',
                'date' => '2026-03-31',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Soporte WebTV CMS en migrador — Detecta config/Config.inc.php automaticamente, extrae credenciales BD y actualiza la config tras importar',
                            'DNS checks lazy via AJAX en /domains — La pagina carga instantaneamente, los checks DNS se hacen en background con spinners progresivos',
                        ],
                        'en' => [
                            'WebTV CMS support in migrator — Detects config/Config.inc.php automatically, extracts DB credentials and updates config after import',
                            'Lazy DNS checks via AJAX on /domains — Page loads instantly, DNS checks run in background with progressive spinners',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Pagina /accounts carga instantanea — Disco leido de BD (cacheado) en vez de du en tiempo real. Actualizado por monitor-collector cada minuto',
                            'IP del servidor cacheada en Settings — No llama a ifconfig.me en cada carga de /domains',
                        ],
                        'en' => [
                            'Instant /accounts page load — Disk read from DB (cached) instead of real-time du. Updated by monitor-collector every minute',
                            'Server IP cached in Settings — No longer calls ifconfig.me on every /domains page load',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.34',
                'date' => '2026-03-31',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Corregida suspension de hostings — Al suspender, la ruta de mantenimiento se duplicaba con la ruta PHP original, permitiendo que el sitio siguiera accesible. Ahora usa PUT por ID que reemplaza la ruta directamente sin duplicados',
                        ],
                        'en' => [
                            'Fixed hosting suspension — When suspending, the maintenance route was duplicated with the original PHP route, allowing the site to remain accessible. Now uses PUT by ID which replaces the route directly without duplicates',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.33',
                'date' => '2026-03-31',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'request_terminate_timeout en todos los pools FPM — Mata scripts PHP que tarden mas de 120s, evitando que loops infinitos saturen la CPU. Aplicado a todos los pools existentes y por defecto en nuevos hostings',
                        ],
                        'en' => [
                            'request_terminate_timeout on all FPM pools — Kills PHP scripts running longer than 120s, preventing infinite loops from saturating CPU. Applied to all existing pools and by default on new hostings',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Corregido suspendAccount/activateAccount con PHP multi-version — Ahora recibe la version PHP del hosting en vez de usar el default global. Busca el pool en todas las versiones instaladas si no lo encuentra',
                        ],
                        'en' => [
                            'Fixed suspendAccount/activateAccount with multi-PHP — Now receives the hosting PHP version instead of using the global default. Searches all installed PHP versions if pool not found',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.32',
                'date' => '2026-03-31',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Modo vhost root en migracion — Poner la ruta del vhost (sin httpdocs) copia todo el directorio incluyendo .git y carpetas hermanas. Detecta automaticamente el proyecto dentro de httpdocs/',
                            'Checkbox "Copiar absolutamente todo" — Sin exclusiones de ningún tipo, oculta el selector de carpetas',
                            'Funcion setupPostgresDb() centralizada — Crea usuario, BD, importa dump, corrige ownership de todas las tablas/secuencias, aplica GRANT ALL y verifica conexion. Usada por Opcion 2, Opcion 3 y Resume',
                            'Listado completo de carpetas remotas — Ahora lista carpetas ocultas (.git, .claude, etc.) y carpetas de sistema (logs, tmp) en el selector de carpetas',
                        ],
                        'en' => [
                            'Vhost root mode in migration — Entering the vhost path (without httpdocs) copies the entire directory including .git and sibling folders. Automatically detects the project inside httpdocs/',
                            'Copy absolutely everything checkbox — No exclusions of any kind, hides the folder selector',
                            'Centralized setupPostgresDb() function — Creates user, DB, imports dump, fixes ownership of all tables/sequences, applies GRANT ALL and verifies connection. Used by Option 2, Option 3 and Resume',
                            'Complete remote folder listing — Now lists hidden folders (.git, .claude, etc.) and system folders (logs, tmp) in the folder selector',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'SCP como metodo de descarga prioritario — Mas fiable para archivos grandes. HTTP como fallback',
                            'Destino local se auto-ajusta — Si la ruta remota es vhost root, el destino local cambia a home_dir automaticamente',
                            'Ruta remota pre-rellenada — El campo de ruta remota en Opcion 3 viene con el valor correcto (sin /public)',
                            'Exclusion automatica de .claude, .vscode-server, .codex, .cline, .copilot en el tar (salvo con "copiar todo")',
                            'PostgreSQL: ownership y permisos corregidos automaticamente tras importar — Elimina errores de "permission denied" y "role does not exist"',
                        ],
                        'en' => [
                            'SCP as priority download method — More reliable for large files. HTTP as fallback',
                            'Local target auto-adjusts — If remote path is vhost root, local target changes to home_dir automatically',
                            'Remote path pre-filled — The remote path field in Option 3 comes with the correct value (without /public)',
                            'Automatic exclusion of .claude, .vscode-server, .codex, .cline, .copilot in tar (unless "copy everything")',
                            'PostgreSQL: ownership and permissions automatically fixed after import — Eliminates "permission denied" and "role does not exist" errors',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Corregida deteccion DB_CONNECTION en Laravel para Opcion 3 — La Opcion 3 tenia logica inline duplicada que no leia el driver. Ahora reutiliza parseLaravelEnv()',
                            'Corregido resume usando dump equivocado — Ahora usa el dump mas reciente en vez del primero alfabeticamente',
                            'Corregido .env no actualizado tras Opcion 3 — Las credenciales locales se escriben correctamente con el puerto adecuado (5432 para pgsql, 3306 para mysql)',
                        ],
                        'en' => [
                            'Fixed DB_CONNECTION detection in Laravel for Option 3 — Option 3 had duplicated inline logic that did not read the driver. Now reuses parseLaravelEnv()',
                            'Fixed resume using wrong dump file — Now uses the most recent dump instead of the first alphabetically',
                            'Fixed .env not updated after Option 3 — Local credentials are correctly written with the appropriate port (5432 for pgsql, 3306 for mysql)',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.30',
                'date' => '2026-03-30',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Portal de Clientes (Fase 0-3) — Nuevo portal independiente en puerto 8446 para que los clientes gestionen sus hostings, archivos y perfil',
                            'File Manager — Navegador de archivos con subida, descarga, editor de codigo, crear carpetas y eliminar. Ejecuta operaciones como el usuario del hosting via wrapper seguro',
                            'Sistema de invitaciones por email — El admin invita al cliente con un link seguro para que cree su propia contraseña. Token SHA-256 con caducidad 48h',
                            'Sistema de templates — Temas Light y Dark intercambiables desde Settings, con color de sidebar personalizable (10 presets + color picker)',
                            'Settings > Portal Clientes — Tabs de Acceso Clientes y Apariencia, gestion de acceso con invitar/reset/revocar, estado del portal y licencia',
                            'Perfil del cliente — Editar nombre, email, empresa, telefono y cambiar contraseña desde el portal',
                            'Dashboard con acordeon estilo Plesk — Cada hosting se despliega inline con tabs Info, Dominios, BD y Archivos',
                            'Vista detalle de hosting — Cabecera reutilizable con tabs Dashboard, Dominios, Archivos, y pagina completa',
                            'Router group() — Soporte para registrar rutas externas con prefijo y middleware independiente (para el portal)',
                            'LicenseService con JWT — Constantes de features del portal, verificacion JWT skeleton, portal stub para instalaciones sin licencia',
                            'Interfaces PortalProviderInterface y FileManagerInterface — Contratos para el modulo portal externo',
                            'Auto-heal TLS en cluster-worker — Regenera politicas TLS automaticamente cada minuto si detecta que faltan o estan incorrectas',
                        ],
                        'en' => [
                            'Customer Portal (Phase 0-3) — New independent portal on port 8446 for customers to manage their hostings, files and profile',
                            'File Manager — File browser with upload, download, code editor, create folders and delete. Runs operations as hosting user via secure wrapper',
                            'Email invitation system — Admin invites customer with secure link to create their own password. SHA-256 token with 48h expiry',
                            'Template system — Light and Dark themes switchable from Settings, with customizable sidebar color (10 presets + color picker)',
                            'Settings > Portal Clients — Customer Access and Appearance tabs, access management with invite/reset/revoke, portal status and license',
                            'Customer profile — Edit name, email, company, phone and change password from the portal',
                            'Plesk-style accordion dashboard — Each hosting expands inline with Info, Domains, DB and Files tabs',
                            'Hosting detail view — Reusable header with Dashboard, Domains, Files tabs, and full page view',
                            'Router group() — Support for external route registration with prefix and independent middleware (for portal)',
                            'LicenseService with JWT — Portal feature constants, JWT verification skeleton, portal stub for unlicensed installs',
                            'PortalProviderInterface and FileManagerInterface — Contracts for external portal module',
                            'TLS auto-heal in cluster-worker — Automatically regenerates TLS policies every minute if missing or incorrect',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Politicas TLS idempotentes — ensureTlsCatchAllPolicy() ahora genera el estado correcto desde cero, sin depender de lo que haya en Caddy',
                            'patchTlsPolicies() usa DELETE + PATCH — Reemplaza completamente las politicas en vez de mezclar con las del Caddyfile',
                            'max_execution_time del panel subido a 3600s — Migraciones de sitios grandes ya no mueren por timeout',
                            'Exclusiones lsyncd ampliadas — .copilot, .cache, .glide_cache, glide_cache, proxy_cache excluidos de la replicacion',
                            'CSP del portal con unsafe-inline para scripts — Necesario para onclick y scripts inline en el file manager',
                        ],
                        'en' => [
                            'Idempotent TLS policies — ensureTlsCatchAllPolicy() now builds correct state from scratch regardless of current Caddy state',
                            'patchTlsPolicies() uses DELETE + PATCH — Fully replaces policies instead of merging with Caddyfile ones',
                            'Panel max_execution_time raised to 3600s — Large site migrations no longer die from timeout',
                            'Extended lsyncd exclusions — .copilot, .cache, .glide_cache, glide_cache, proxy_cache excluded from replication',
                            'Portal CSP with unsafe-inline for scripts — Required for onclick and inline scripts in file manager',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Corregida deteccion PostgreSQL en Laravel — parseLaravelEnv() no leia DB_CONNECTION, causando que proyectos pgsql usaran mysqldump. Ahora detecta el driver correctamente',
                            'Corregido caddy reload borrando politicas TLS — El cluster-worker ahora detecta y regenera politicas perdidas automaticamente',
                        ],
                        'en' => [
                            'Fixed PostgreSQL detection in Laravel — parseLaravelEnv() was not reading DB_CONNECTION, causing pgsql projects to use mysqldump. Now detects driver correctly',
                            'Fixed caddy reload wiping TLS policies — Cluster-worker now detects and regenerates lost policies automatically',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.29',
                'date' => '2026-03-29',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Standalone Redirects — Crear redirecciones de dominio sin necesidad de cuenta de hosting, asignables a cliente, desde la pagina de Dominios',
                            'Auto document root public/ — La migracion detecta automaticamente proyectos Laravel/MuseDock con public/index.php y cambia el document root a public/',
                            'Verificacion de integridad en migraciones — Compara tamano de descarga con el remoto, test de tar.gz antes de extraer, reintento SCP automatico si descarga HTTP incompleta',
                            'Botones Cancelar/Reintentar en migraciones — Cuando una migracion se queda colgada, aparecen botones para cancelar, reintentar todo o continuar solo la importacion de BD pendiente',
                            'Endpoint Resume BD — Si la migracion murio durante la importacion, se puede retomar solo la BD sin volver a descargar archivos',
                        ],
                        'en' => [
                            'Standalone Redirects — Create domain redirects without a hosting account, assignable to customers, from the Domains page',
                            'Auto document root public/ — Migration automatically detects Laravel/MuseDock projects with public/index.php and changes document root to public/',
                            'Integrity verification in migrations — Compares download size with remote, tar.gz test before extraction, automatic SCP retry if HTTP download incomplete',
                            'Cancel/Retry buttons in migrations — When a migration stalls, buttons appear to cancel, retry all, or continue only the pending DB import',
                            'Resume DB endpoint — If migration died during import, DB can be resumed without re-downloading files',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Timeout de migracion aumentado a 1 hora — El panel PHP ya no mata migraciones de sitios grandes (antes: 10 min)',
                            'Timeout de tar remoto aumentado a 15 min — Sitios grandes ya no generan backups truncados (antes: 30 seg)',
                            'Exclusiones lsyncd mejoradas — Cachees de imagenes (.glide_cache, proxy_cache) y herramientas de desarrollo (.copilot, .cache) excluidas de la replicacion',
                            'Pagina de Dominios separada — Aliases/redirects de hosting y standalone redirects en secciones diferentes para mayor claridad',
                            'Campos SSH siempre visibles en migracion BD standalone — Eliminada casilla innecesaria, SSH es el metodo por defecto',
                            'Confirmacion con password de admin para eliminar redirects standalone',
                        ],
                        'en' => [
                            'Migration timeout increased to 1 hour — Panel PHP no longer kills large site migrations (was: 10 min)',
                            'Remote tar timeout increased to 15 min — Large sites no longer generate truncated backups (was: 30 sec)',
                            'Improved lsyncd exclusions — Image caches (.glide_cache, proxy_cache) and dev tools (.copilot, .cache) excluded from replication',
                            'Domains page separated — Hosting aliases/redirects and standalone redirects in different sections for clarity',
                            'SSH fields always visible in standalone DB migration — Removed unnecessary checkbox, SSH is the default method',
                            'Admin password confirmation required to delete standalone redirects',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Corregido tar truncado en migraciones — El timeout de 30s del SSH causaba que el tar se cortara en sitios grandes, resultando en archivos faltantes',
                            'Corregida descarga incompleta sin deteccion — Ahora se verifica el tamano y la integridad del tar antes de extraer',
                        ],
                        'en' => [
                            'Fixed truncated tar in migrations — The 30s SSH timeout caused tar to be cut off on large sites, resulting in missing files',
                            'Fixed undetected incomplete downloads — Size and tar integrity are now verified before extraction',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.28',
                'date' => '2026-03-28',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Politicas TLS multi-cuenta Cloudflare — Caddy genera certificados SSL usando el token correcto segun la cuenta CF donde este cada dominio, soportando multiples cuentas CF simultaneas',
                            'Refresco automatico de zonas Cloudflare — Al crear un hosting, alias o redirect con un dominio no conocido, el panel consulta la API de CF y actualiza la lista de zonas automaticamente',
                            'Subdominios en pagina de dominios ��� La vista /domains ahora muestra los subdominios debajo de cada dominio principal con badge y estado DNS',
                            'Full Manager con dominio preseleccionado — Al hacer clic en "Full Manager" desde la ficha de un hosting, la pagina de Cloudflare DNS abre con la zona del dominio ya seleccionada',
                        ],
                        'en' => [
                            'Multi-account Cloudflare TLS policies — Caddy generates SSL certificates using the correct token for each domain based on which CF account it belongs to, supporting multiple CF accounts simultaneously',
                            'Automatic Cloudflare zone refresh — When creating a hosting, alias or redirect with an unknown domain, the panel queries the CF API and updates the zone list automatically',
                            'Subdomains in domains page — The /domains view now shows subdomains below each main domain with badge and DNS status',
                            'Full Manager with preselected domain — Clicking "Full Manager" from a hosting account page opens Cloudflare DNS with the domain zone already selected',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Corregido error SSL 525 en dominios de cuentas CF secundarias ��� Los certificados fallaban porque Caddy usaba un unico token para todos los dominios; ahora cada cuenta CF tiene su propia politica TLS',
                            'Corregido nombre duplicado de subdominios en /domains — Se mostraba sub.dominio.com.dominio.com en vez de sub.dominio.com',
                        ],
                        'en' => [
                            'Fixed SSL 525 error for domains in secondary CF accounts — Certificates failed because Caddy used a single token for all domains; now each CF account has its own TLS policy',
                            'Fixed duplicated subdomain name in /domains — Was showing sub.domain.com.domain.com instead of sub.domain.com',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.27',
                'date' => '2026-03-28',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Deteccion automatica de proyectos en migracion — El migrador ahora detecta automaticamente MuseDock CMS, Laravel, WordPress y Zend/SocialEngine sin necesidad de seleccionar manualmente el tipo',
                            'Soporte Zend/SocialEngine — Detecta application/settings/database.php y extrae credenciales (host, username, password, dbname) automaticamente',
                            'Soporte MuseDock CMS — Detecta archivo muse + .env con credenciales DB_NAME, DB_USER, DB_PASS y DB_DRIVER',
                            'Soporte PostgreSQL en migracion — Cuando el proyecto usa DB_DRIVER=pgsql, se usa pg_dump/psql en lugar de mysqldump/mysql',
                            'Modo Auto en migracion de BD standalone — Nuevo boton "Auto" que detecta el tipo de proyecto sin seleccion manual',
                        ],
                        'en' => [
                            'Automatic project detection in migration — The migrator now automatically detects MuseDock CMS, Laravel, WordPress and Zend/SocialEngine without manual selection',
                            'Zend/SocialEngine support — Detects application/settings/database.php and extracts credentials (host, username, password, dbname) automatically',
                            'MuseDock CMS support — Detects muse file + .env with DB_NAME, DB_USER, DB_PASS and DB_DRIVER credentials',
                            'PostgreSQL support in migration — When the project uses DB_DRIVER=pgsql, pg_dump/psql are used instead of mysqldump/mysql',
                            'Auto mode in standalone DB migration — New "Auto" button that detects the project type without manual selection',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Deteccion de proyectos en subdominios — Ahora detecta MuseDock, Laravel, WordPress y Zend en subdominios migrados',
                            'Menos conexiones SSH — La deteccion de proyecto se hace en una sola llamada SSH en vez de multiples',
                        ],
                        'en' => [
                            'Project detection in subdomains — Now detects MuseDock, Laravel, WordPress and Zend in migrated subdomains',
                            'Fewer SSH connections — Project detection now uses a single SSH call instead of multiple',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Corregido error PREG_OFFSET_CAPTURE en WP-Cron — La constante PHP estaba mal referenciada dentro del namespace, causando error 500 al desactivar WP-Cron',
                            'Corregida falsa deteccion Laravel — Archivos .env sin DB_DATABASE (como los de SocialEngine) ya no se detectan como Laravel, se continua con la cascada de deteccion',
                            'Excluido dominio principal de lista de subdominios — El propio dominio de la cuenta ya no aparece como subdominio a migrar',
                            'Corregido tar exit code 1 en subdominios — Archivos que cambian durante compresion se tratan como warning, no como error fatal',
                            'Corregida re-migracion de subdominios — Si un subdominio ya existe de un intento anterior, se reutiliza en vez de fallar',
                        ],
                        'en' => [
                            'Fixed false Laravel detection — .env files without DB_DATABASE (like SocialEngine ones) are no longer detected as Laravel, detection cascade continues',
                            'Excluded main domain from subdomain list — The account own domain no longer appears as a subdomain to migrate',
                            'Fixed tar exit code 1 for subdomains — Files changed during compression are treated as warning, not fatal error',
                            'Fixed subdomain re-migration — If a subdomain already exists from a previous attempt, it is reused instead of failing',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.25',
                'date' => '2026-03-28',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Toggles Email/Telegram en alertas — En Monitor > Alert Settings se puede activar o desactivar independientemente el envio de alertas por email y por Telegram',
                            'Gestion de WP-Cron — Deteccion automatica de WordPress en cada cuenta. Card con estado de WP-Cron (activo/desactivado) y boton para activar/desactivar',
                            'Desactivar WP-Cron masivo — Boton en el listado de hostings para desactivar WP-Cron en todos los WordPress activos de una vez',
                        ],
                        'en' => [
                            'Email/Telegram toggles for alerts — In Monitor > Alert Settings you can independently enable or disable alert notifications via email and Telegram',
                            'WP-Cron management — Automatic WordPress detection per account. Card showing WP-Cron status (active/disabled) with toggle button',
                            'Bulk disable WP-Cron — Button in hosting list to disable WP-Cron in all active WordPress accounts at once',
                        ],
                    ],
                    'improved' => [
                        'es' => [],
                        'en' => [],
                    ],
                    'fixed' => [
                        'es' => [],
                        'en' => [],
                    ],
                ],
            ],
            [
                'version' => '1.0.24',
                'date' => '2026-03-28',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Propagacion de token Cloudflare a slaves — Al marcar "Actualizar token de Caddy" en el master, el token se propaga automaticamente a /etc/default/caddy de todos los slaves via sync de cluster',
                        ],
                        'en' => [
                            'Cloudflare token propagation to slaves — When checking "Update Caddy token" on master, the token is automatically propagated to /etc/default/caddy on all slaves via cluster sync',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Dashboard SSL: aviso mejorado con contexto segun rol — Slave muestra instrucciones para configurar desde el master; Master/standalone muestra link directo a Settings; todos muestran nota sobre importancia para slaves',
                        ],
                        'en' => [
                            'Dashboard SSL: improved warning with role-specific context — Slave shows instructions to configure from master; Master/standalone shows direct link to Settings; all show note about importance for slaves',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Slaves sin token Cloudflare — Los slaves no tenian forma de obtener el token de Caddy ya que /etc/default/caddy no se replica por BD ni por lsyncd. Ahora se propaga desde el master al sincronizar cuentas Cloudflare',
                            'Dashboard: notas informativas con fondo blanco ilegible en tema oscuro — Cambiado a fondo oscuro semitransparente consistente',
                        ],
                        'en' => [
                            'Slaves without Cloudflare token — Slaves had no way to get the Caddy token since /etc/default/caddy is not replicated via DB or lsyncd. Now propagated from master when syncing Cloudflare accounts',
                            'Dashboard: informational notes with white background unreadable in dark theme — Changed to consistent semi-transparent dark background',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.23',
                'date' => '2026-03-28',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Listado de hostings: contador total con badges de activos/suspendidos, buscador en tiempo real (Ctrl+K) y columna de alias/redirecciones/subdominios',
                            'Modal de alias y redirecciones — Al pulsar los badges se muestra un modal con el detalle de cada alias (dominio clicable) y redireccion (codigo 301/302, preservar ruta)',
                        ],
                        'en' => [
                            'Hosting list: total counter with active/suspended badges, real-time search (Ctrl+K) and alias/redirect/subdomain column',
                            'Alias and redirect modal — Clicking badges shows a modal with alias details (clickable domain) and redirects (301/302 code, preserve path)',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Botones de accion en listado de hostings — Rueda de configuracion + ojo para visitar el sitio en nueva pestana',
                        ],
                        'en' => [
                            'Hosting list action buttons — Settings gear + eye to visit site in new tab',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Dashboard: nota de MuseDock CMS sobre token Cloudflare con fondo blanco ilegible en tema oscuro — Cambiado a fondo oscuro semitransparente',
                        ],
                        'en' => [
                            'Dashboard: MuseDock CMS Cloudflare token note had white background unreadable in dark theme — Changed to semi-transparent dark background',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.22',
                'date' => '2026-03-28',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Editar credenciales de base de datos — Permite cambiar usuario y/o contrasena de bases de datos MySQL y PostgreSQL desde el panel, con generador de contrasenas y sincronizacion al cluster',
                        ],
                        'en' => [
                            'Edit database credentials — Change MySQL/PostgreSQL database user and/or password from the panel, with password generator and cluster sync',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Migracion WordPress: regex wp-config.php mejorado — Ahora soporta comillas simples, dobles y mixtas en define(). Verifica que el reemplazo se aplico correctamente',
                            'Migracion: verificacion de credenciales MySQL — Tras crear usuario/BD, verifica que las credenciales funcionan y reintenta ALTER USER si falla',
                            'Migracion: deteccion de errores MySQL — Se verifica la salida de todos los comandos MySQL (creacion de BD, usuario e importacion de dump) y se informa al usuario si hay errores',
                        ],
                        'en' => [
                            'WordPress migration: improved wp-config.php regex — Now supports single, double and mixed quotes in define(). Verifies replacement was applied correctly',
                            'Migration: MySQL credential verification — After creating user/DB, verifies credentials work and retries ALTER USER if they fail',
                            'Migration: MySQL error detection — All MySQL commands (DB creation, user creation, dump import) are checked for errors and reported to the user',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Migracion WordPress: nombre de BD no actualizado en wp-config.php — El regex no coincidía con formatos como define( \'DB_NAME\', \'valor\' ) con espacios. Corregido con regex flexible',
                            'Migracion WordPress: contrasena MySQL no aplicada — La creacion del usuario no verificaba el resultado ni la conectividad. Ahora se verifica y reintenta',
                        ],
                        'en' => [
                            'WordPress migration: DB name not updated in wp-config.php — Regex did not match formats like define( \'DB_NAME\', \'value\' ) with spaces. Fixed with flexible regex',
                            'WordPress migration: MySQL password not applied — User creation did not verify result or connectivity. Now verified and retried',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.20',
                'date' => '2026-03-28',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Eliminacion completa de cuentas — Modal de confirmacion con contrasena admin, opciones para eliminar archivos, bases de datos y correo. Aviso de propagacion al cluster',
                            'Promover subdominio a cuenta independiente — Convierte un subdominio en cuenta de hosting con su propio usuario Linux, FPM pool, vhost y ruta Caddy',
                        ],
                        'en' => [
                            'Full account deletion — Confirmation modal with admin password, options to delete files, databases and mail. Cluster propagation warning',
                            'Promote subdomain to independent account — Converts a subdomain into a hosting account with its own Linux user, FPM pool, vhost and Caddy route',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Eliminacion de cuenta sincronizada al cluster — Los nodos slave ahora reciben y ejecutan la eliminacion completa: archivos, BDs, correo, subdominios y rutas Caddy',
                            'Modal de eliminacion con opciones detalladas — Muestra contador de BDs, subdominios, cuentas de correo afectadas e indicador de propagacion al cluster',
                        ],
                        'en' => [
                            'Account deletion synced to cluster — Slave nodes now receive and execute full deletion: files, DBs, mail, subdomains and Caddy routes',
                            'Delete modal with detailed options — Shows DB count, subdomains, mail accounts affected and cluster propagation indicator',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Sincronizacion de eliminacion de hosting al slave — SystemService::deleteAccount() se llamaba con 1 parametro en vez de 3, causando error en el slave. Ahora se pasan username, domain y home_dir correctamente',
                            'Tabla hosting_subdomains no creada — La migracion se registro como ejecutada pero la tabla no existia. Corregido',
                        ],
                        'en' => [
                            'Hosting deletion sync to slave — SystemService::deleteAccount() was called with 1 parameter instead of 3, causing slave error. Now passes username, domain and home_dir correctly',
                            'hosting_subdomains table not created — Migration was recorded as executed but table did not exist. Fixed',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.19',
                'date' => '2026-03-27',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Sistema de subdominios — Crear y eliminar subdominios con carpeta propia (/vhosts/dominio.com/sub.dominio.com/) y ruta Caddy independiente, compartiendo usuario Linux y PHP-FPM de la cuenta padre',
                            'Adoptar cuenta como subdominio — Si existe una cuenta independiente (ej: api.dominio.com), se puede adoptar como subdominio de dominio.com: mueve archivos, elimina usuario/FPM independiente, reasigna BDs y crea ruta Caddy bajo el padre',
                            'Migracion SSH: deteccion de subdominios Plesk — Al probar conexion SSH, detecta automaticamente carpetas tipo subdominio en el vhost remoto, con deteccion de proyecto (Laravel/WordPress) y tamano, tanto con httpdocs como sin el',
                            'Migracion SSH: selector de subdominios y carpetas — Checkboxes para seleccionar subdominios a migrar (marcados por defecto) y carpetas adicionales del vhost. Cada subdominio se migra de forma completa e independiente (archivos + BD + .env/wp-config)',
                            'Sincronizacion cluster de subdominios — Operaciones add_subdomain, remove_subdomain y sync_subdomains para mantener subdominios sincronizados entre master y slave',
                        ],
                        'en' => [
                            'Subdomain system — Create and delete subdomains with own folder (/vhosts/domain.com/sub.domain.com/) and independent Caddy route, sharing parent account Linux user and PHP-FPM pool',
                            'Adopt account as subdomain — If an independent account exists (e.g., api.domain.com), it can be adopted as subdomain of domain.com: moves files, removes independent user/FPM, reassigns DBs and creates Caddy route under parent',
                            'SSH Migration: Plesk subdomain detection — SSH test auto-detects subdomain folders in remote vhost, with project detection (Laravel/WordPress) and size, with or without httpdocs',
                            'SSH Migration: subdomain and folder selector — Checkboxes to select subdomains to migrate (checked by default) and additional vhost folders. Each subdomain is fully migrated independently (files + DB + .env/wp-config)',
                            'Cluster subdomain sync — add_subdomain, remove_subdomain and sync_subdomains operations to keep subdomains in sync between master and slave',
                        ],
                    ],
                    'improved' => [
                        'es' => [],
                        'en' => [],
                    ],
                    'fixed' => [
                        'es' => [],
                        'en' => [],
                    ],
                ],
            ],
            [
                'version' => '1.0.18',
                'date' => '2026-03-27',
                'badge' => 'danger',
                'changes' => [
                    'new' => [
                        'es' => [],
                        'en' => [],
                    ],
                    'improved' => [
                        'es' => [],
                        'en' => [],
                    ],
                    'fixed' => [
                        'es' => [
                            'Sobreescritura de backups de BD en nodo remoto — Database::execute() no existe, cambiado a Database::update()',
                            'Transferencia de backups de BD (individual y masiva) — El token CSRF se enviaba como _token en vez de _csrf_token, causando rechazo 403 silencioso. Las transferencias ahora funcionan correctamente',
                            'Recarga de pagina tras actualizar panel — El polling verificaba /api/status que requiere sesion activa; si la sesion expira al reiniciar, nunca se recargaba. Ahora verifica la URL principal que responde con cualquier codigo HTTP',
                        ],
                        'en' => [
                            'DB backup overwrite on remote node — Database::execute() does not exist, changed to Database::update()',
                            'DB backup transfer (single and bulk) — CSRF token was sent as _token instead of _csrf_token, causing silent 403 rejection. Transfers now work correctly',
                            'Page reload after panel update — Polling checked /api/status which requires active session; if session expires on restart, panel returned 401 and never reloaded. Now checks main URL which responds with any HTTP code',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.17',
                'date' => '2026-03-26',
                'badge' => 'danger',
                'changes' => [
                    'new' => [
                        'es' => [],
                        'en' => [],
                    ],
                    'improved' => [
                        'es' => [
                            'Actualizacion del panel — El polling de progreso ahora se inicia inmediatamente via AJAX sin depender del reload de la pagina, solucionando el problema en slaves donde la pagina no se recargaba tras la actualizacion',
                            'Resultados de transferencia masiva — Muestra detalle de errores individuales y mensaje informativo cuando no hay transferencias',
                        ],
                        'en' => [
                            'Panel update — Progress polling now starts immediately via AJAX without depending on page reload, fixing the issue on slaves where the page did not reload after update',
                            'Bulk transfer results — Shows individual error details and informative message when no transfers occur',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Transferencia de backups de BD a nodos remotos fallaba silenciosamente — Faltaba el import de Database en ClusterApiController, causando error 500 en list-db-backups y receive-db-backup',
                        ],
                        'en' => [
                            'DB backup transfer to remote nodes was silently failing — Missing Database import in ClusterApiController caused error 500 on list-db-backups and receive-db-backup',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.16',
                'date' => '2026-03-26',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Transferencia de backups de BD a nodos remotos — Boton individual y transferencia masiva con seleccion multiple, deteccion de duplicados y opcion de sobreescribir',
                            'Seleccion masiva en backups de BD — Checkboxes, seleccionar todos, barra de acciones masivas (transferir/eliminar)',
                            'Eliminacion masiva de backups de BD via AJAX',
                        ],
                        'en' => [
                            'DB backup transfer to remote nodes — Individual button and bulk transfer with multi-select, duplicate detection, and overwrite option',
                            'Bulk selection for DB backups — Checkboxes, select all, bulk action bar (transfer/delete)',
                            'Bulk delete DB backups via AJAX',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Confirmacion modal al eliminar servidores failover y cuentas Cloudflare en configuracion cluster',
                            'Persistencia de tabs en cluster — Al guardar configuracion, la pagina vuelve al tab correspondiente (failover, nodos, archivos, configuracion, cola)',
                            'Verificacion de contraseña de admin al eliminar nodos del cluster',
                        ],
                        'en' => [
                            'Confirmation modal when deleting failover servers and Cloudflare accounts in cluster settings',
                            'Tab persistence in cluster — After saving, the page returns to the corresponding tab (failover, nodes, files, config, queue)',
                            'Admin password verification when removing cluster nodes',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Backups de BD MySQL fallaban — Se usaba el cliente mysql en vez de mysqldump para generar dumps',
                            'Redirect de tabs en cluster apuntaba a #tab-failover que no coincidia con el hash del JS (#failover)',
                        ],
                        'en' => [
                            'MySQL DB backups were failing — mysql client was used instead of mysqldump for generating dumps',
                            'Cluster tab redirect pointed to #tab-failover which did not match the JS tab hash (#failover)',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.15',
                'date' => '2026-03-26',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Exclusiones integradas en rsync — Los directorios de herramientas AI/IDE (.claude/, .codex/, .cline/, .vscode-server/, .git/) se excluyen automaticamente de la sincronizacion periodica rsync y HTTPS, igual que en lsyncd',
                        ],
                        'en' => [
                            'Built-in rsync exclusions — AI/IDE tool directories (.claude/, .codex/, .cline/, .vscode-server/, .git/) are now automatically excluded from periodic rsync and HTTPS sync, matching lsyncd behavior',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Exclusiones lsyncd ampliadas — Añadidos .codex/ y .cline/ a las exclusiones por defecto de lsyncd',
                        ],
                        'en' => [
                            'Expanded lsyncd exclusions — Added .codex/ and .cline/ to lsyncd default exclusions',
                        ],
                    ],
                    'fixed' => [
                        'es' => [],
                        'en' => [],
                    ],
                ],
            ],
            [
                'version' => '1.0.13',
                'date' => '2026-03-26',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Vista de edicion en Slave — El slave puede acceder a /accounts/{id}/edit para ver los ajustes actuales (PHP, cuota, document root) pero con todos los formularios deshabilitados. Banner informativo y sin opciones de renombrar/contraseña',
                        ],
                        'en' => [
                            'Edit view on Slave — Slave can access /accounts/{id}/edit to view current settings (PHP, quota, document root) but with all forms disabled. Info banner and no rename/password options',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Recarga post-actualizacion — Mejorado el polling del actualizador: detecta restart del panel, muestra "Reiniciando panel...", reintenta reload hasta que el panel responda, y muestra confirmacion verde al completar',
                        ],
                        'en' => [
                            'Post-update reload — Improved updater polling: detects panel restart, shows "Restarting panel...", retries reload until panel responds, and shows green confirmation on completion',
                        ],
                    ],
                    'fixed' => [
                        'es' => [],
                        'en' => [],
                    ],
                ],
            ],
            [
                'version' => '1.0.12',
                'date' => '2026-03-26',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Modo solo lectura en Slave — La vista de hosting en servidores Slave oculta botones de edicion, eliminacion, alias/redirecciones y acciones. Muestra banner "Servidor Slave — Modo solo lectura"',
                            'Banner Slave en Settings — Todas las paginas de Settings muestran un aviso cuando el servidor es Slave indicando que los ajustes son de solo consulta',
                        ],
                        'en' => [
                            'Read-only mode on Slave — Hosting detail view on Slave servers hides edit, delete, alias/redirect and action buttons. Shows "Slave Server — Read-only mode" banner',
                            'Slave banner in Settings — All Settings pages show a notice when server is Slave indicating settings are read-only',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Cuota ilimitada en vista de hosting — Cuando disk_quota_mb es 0 (ilimitado), muestra el uso real con simbolo infinito en vez de barra de progreso vacia y "0 MB"',
                        ],
                        'en' => [
                            'Unlimited quota in hosting detail — When disk_quota_mb is 0 (unlimited), shows actual usage with infinity symbol instead of empty progress bar and "0 MB"',
                        ],
                    ],
                    'fixed' => [
                        'es' => [],
                        'en' => [],
                    ],
                ],
            ],
            [
                'version' => '1.0.11',
                'date' => '2026-03-26',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Auto-reconciliacion de bases de datos via heartbeat — El master envia un hash de las asociaciones de BD en cada heartbeat. Si el slave detecta diferencias, responde con db_hash_mismatch y el master encola automaticamente la sincronizacion completa de asociaciones de BD. No requiere accion manual',
                        ],
                        'en' => [
                            'Auto-reconciliation of databases via heartbeat — Master sends a hash of DB associations in each heartbeat. If slave detects differences, it responds with db_hash_mismatch and master auto-enqueues full DB association sync. No manual action required',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Texto de Sincronizacion Completa mejorado — Ahora incluye paso 3 (Bases de datos: dump + restore) y explicacion detallada de cuando se usa replicacion streaming vs copia periodica. Paso 1 tambien menciona la sincronizacion de alias, redirecciones y bases de datos',
                        ],
                        'en' => [
                            'Improved Full Sync description — Now includes step 3 (Databases: dump + restore) and detailed explanation of when streaming replication vs periodic copy is used. Step 1 also mentions sync of aliases, redirects and databases',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Fecha en formato espanol en /databases — La fecha de ultima sincronizacion de BD en el slave ahora se muestra en formato dd/mm/aaaa en vez de aaaa-mm-dd',
                            'Codigos ANSI en actualizador web — Eliminados caracteres de escape de color ([0;32m, etc.) en migrate.php y en la lectura del log. migrate.php ahora detecta si es terminal; UpdateService limpia ANSI como fallback',
                            'Recarga automatica tras actualizar — El polling del actualizador ahora reintenta hasta 10 veces consecutivas si el panel se reinicia, en vez de intentar recargar una sola vez y quedarse colgado',
                        ],
                        'en' => [
                            'Spanish date format on /databases — The last DB sync date on slave now shows in dd/mm/yyyy format instead of yyyy-mm-dd',
                            'ANSI codes in web updater — Removed color escape characters ([0;32m, etc.) in migrate.php and log reading. migrate.php now detects terminal; UpdateService strips ANSI as fallback',
                            'Auto-reload after update — Update poller now retries up to 10 consecutive failures if panel restarts, instead of trying to reload once and getting stuck',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.10',
                'date' => '2026-03-26',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Modal de instrucciones Cloudflare — Boton "Instrucciones" en Cuentas Cloudflare con guia paso a paso para crear API Token, explicacion de multiples cuentas y permisos minimos',
                            'Encriptacion de tokens Cloudflare — Los API tokens de Cloudflare ahora se almacenan encriptados con AES-256-CBC en la base de datos. Compatible con tokens legacy en texto plano',
                            'Sync de bases de datos al cluster — Crear, asociar o eliminar bases de datos en el master ahora sincroniza el registro al slave. El Sync Todo tambien incluye todas las bases de datos asociadas a cada hosting (prioridad 7, despues de hostings y aliases)',
                        ],
                        'en' => [
                            'Cloudflare instructions modal — "Instructions" button in Cloudflare Accounts with step-by-step guide to create API Token, multi-account explanation and minimum permissions',
                            'Cloudflare token encryption — Cloudflare API tokens are now stored encrypted with AES-256-CBC in the database. Backward compatible with legacy plain-text tokens',
                            'Database sync to cluster — Creating, associating or deleting databases on master now syncs the registration to slaves. Sync Todo also includes all databases associated to each hosting (priority 7, after hostings and aliases)',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Rendimiento en /accounts — El calculo de uso de disco ahora se hace en una sola llamada du -sm para todos los hostings en vez de una por hosting, reduciendo significativamente el tiempo de carga',
                            'Cuota ilimitada (0MB) — Cuando un hosting tiene cuota 0 (ilimitada) ahora muestra el uso real con simbolo de infinito en vez de una barra de progreso vacia',
                            'Aviso PHP FPM legible — El mensaje "No se encontro el archivo de pool FPM" ahora tiene texto gris claro sobre fondo sutil en vez de texto amarillo sobre fondo crema que era ilegible',
                            'Link a Cloudflare Accounts — El estado vacio del DNS Manager enlaza directamente al tab Failover (#failover) en vez de la raiz de cluster',
                        ],
                        'en' => [
                            'Performance on /accounts — Disk usage calculation now uses a single du -sm call for all hostings instead of one per hosting, significantly reducing page load time',
                            'Unlimited quota (0MB) — When a hosting has quota 0 (unlimited), now shows actual usage with infinity symbol instead of an empty progress bar',
                            'Readable PHP FPM warning — The "Pool FPM file not found" message now has light gray text on subtle background instead of yellow text on cream background which was unreadable',
                            'Link to Cloudflare Accounts — DNS Manager empty state now links directly to the Failover tab (#failover) instead of cluster root',
                        ],
                    ],
                    'fixed' => [
                        'es' => [],
                        'en' => [],
                    ],
                ],
            ],
            [
                'version' => '1.0.9',
                'date' => '2026-03-25',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Cloudflare DNS Manager — Nueva seccion en Settings para gestionar registros DNS de Cloudflare directamente desde el panel. Crear, editar, eliminar registros (A, AAAA, CNAME, MX, TXT, SRV) y activar/desactivar el proxy naranja (CDN/DDoS) con un click',
                            'Deteccion de Cloudflare Proxy en DNS — Los checks DNS ahora detectan si un dominio pasa por Cloudflare Proxy y muestran un badge naranja especifico en vez del warning generico amarillo. Aplica en /domains y en la vista de cada hosting',
                            'Domain Aliases & Redirects en /domains — Los alias y redirecciones ahora aparecen en una tabla dedicada en la pagina de dominios con tipo, DNS status, cuenta destino y fecha de creacion',
                        ],
                        'en' => [
                            'Cloudflare DNS Manager — New section in Settings to manage Cloudflare DNS records directly from the panel. Create, edit, delete records (A, AAAA, CNAME, MX, TXT, SRV) and toggle the orange proxy cloud (CDN/DDoS) with one click',
                            'Cloudflare Proxy detection in DNS — DNS checks now detect if a domain goes through Cloudflare Proxy and show a specific orange badge instead of the generic yellow warning. Applies in /domains and in each hosting detail view',
                            'Domain Aliases & Redirects on /domains — Aliases and redirects now appear in a dedicated table on the domains page with type, DNS status, target account and creation date',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'SSL status con Cloudflare — En la vista de hosting, si el dominio esta detras de Cloudflare Proxy se muestra icono naranja de SSL indicando que el certificado lo proporciona CF. Al desactivar el proxy, Caddy genera certificado automaticamente',
                            'Info box contextual — Nuevo mensaje informativo naranja cuando el dominio usa Cloudflare Proxy, explicando que SSL lo cubre CF y que Caddy genera cert al desactivar proxy',
                            'Leyenda DNS mejorada — La leyenda de la pagina /domains ahora incluye explicacion del badge Cloudflare Proxy y la diferencia entre Alias y Redirect',
                        ],
                        'en' => [
                            'SSL status with Cloudflare — In hosting detail view, if domain is behind Cloudflare Proxy, shows orange SSL icon indicating certificate is provided by CF. When proxy is disabled, Caddy auto-generates certificate',
                            'Contextual info box — New orange info message when domain uses Cloudflare Proxy, explaining that SSL is covered by CF and Caddy generates cert when proxy is disabled',
                            'Improved DNS legend — The /domains page legend now includes Cloudflare Proxy badge explanation and the difference between Alias and Redirect',
                        ],
                    ],
                    'fixed' => [
                        'es' => [],
                        'en' => [],
                    ],
                ],
            ],
            [
                'version' => '1.0.8',
                'date' => '2026-03-25',
                'badge' => 'primary',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Sync de renombrado de usuario al cluster — Renombrar un usuario en el master ahora se propaga automáticamente a los slaves (usuario Linux, PHP-FPM, Caddy, bases de datos)',
                            'Sync de contraseña al cluster — Cambiar la contraseña de un hosting en el master sincroniza el hash al slave (nunca envía texto plano)',
                            'Nodos sincronizados en Dashboard — Cuando no hay alertas, se muestra un banner informativo azul debajo de System Info con los nodos online y su último contacto. Link directo al tab Nodos del cluster',
                            'Limpiar fallidos en Cola — Nuevo botón "Limpiar Fallidos" en la pestaña Cola del cluster para eliminar elementos con status failed, además del existente para completados',
                        ],
                        'en' => [
                            'User rename sync to cluster — Renaming a user on master now propagates to slaves automatically (Linux user, PHP-FPM, Caddy, databases)',
                            'Password sync to cluster — Changing a hosting password on master syncs the hash to the slave (never sends plaintext)',
                            'Synced nodes on Dashboard — When no alerts, an informational blue banner below System Info shows online nodes and their last contact. Direct link to cluster Nodes tab',
                            'Clean failed items in Queue — New "Clean Failed" button in cluster Queue tab to delete items with failed status, in addition to the existing one for completed items',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'CSRF en peticiones AJAX — El middleware ahora detecta peticiones fetch/AJAX y devuelve JSON con error 401/403 en vez de redirigir a HTML, evitando el error "Unexpected token < is not valid JSON"',
                            'Token CSRF en Dashboard — Corregido bug: el fallback usaba $_SESSION[\'csrf_token\'] (sin underscore) en vez de $_SESSION[\'_csrf_token\']. Añadido input hidden CSRF al dashboard',
                            'Notas aclaratorias en Monitor — CPU threshold: indica que es la media de todos los cores. Network threshold: aclara que es Megabits/s con ejemplo (80 Mbps ≈ 10 MB/s)',
                            'Texto de Sync Todo mejorado — Explicación clara: la replicación es automática, Sync Todo re-provisiona hostings existentes (útil al añadir nodo nuevo). Link directo a pestaña Archivos',
                            'Texto de Sincronización Completa — Detalle de los 3 pasos (Hostings API, Archivos rsync SSH, SSL rsync SSH) con nota de idempotencia (seguro repetir)',
                            'Espaciado de botones en Nodos — Botones de acciones con gap-2 y flex-wrap para mejor legibilidad',
                            'Links internos entre pestañas — Los href="#archivos", "#nodos", etc. dentro del cluster ahora activan el tab correspondiente via Bootstrap',
                            'Redirección a tab Cola — Limpiar cola redirige a #cola en vez de la raíz del cluster',
                        ],
                        'en' => [
                            'CSRF on AJAX requests — Middleware now detects fetch/AJAX requests and returns JSON with 401/403 error instead of redirecting to HTML, fixing the "Unexpected token < is not valid JSON" error',
                            'CSRF token on Dashboard — Fixed bug: fallback used $_SESSION[\'csrf_token\'] (no underscore) instead of $_SESSION[\'_csrf_token\']. Added hidden CSRF input to dashboard',
                            'Clarification notes in Monitor — CPU threshold: indicates it\'s the average across all cores. Network threshold: clarifies it\'s Megabits/s with example (80 Mbps ≈ 10 MB/s)',
                            'Improved Sync Todo text — Clear explanation: replication is automatic, Sync Todo re-provisions existing hostings (useful when adding new node). Direct link to Files tab',
                            'Full Sync text improved — Detail of 3 steps (Hostings API, Files rsync SSH, SSL rsync SSH) with idempotency note (safe to repeat)',
                            'Button spacing in Nodes — Action buttons with gap-2 and flex-wrap for better readability',
                            'Internal tab links — href="#archivos", "#nodos", etc. inside cluster now activate the corresponding tab via Bootstrap',
                            'Redirect to Queue tab — Clean queue redirects to #cola instead of cluster root',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Botón Reactivar nodo en Dashboard — Devolvía "Unexpected token < is not valid JSON" porque el CSRF fallaba y el middleware redirigía a HTML. Corregido con detección AJAX + token CSRF correcto',
                        ],
                        'en' => [
                            'Reactivate node button on Dashboard — Returned "Unexpected token < is not valid JSON" because CSRF failed and middleware redirected to HTML. Fixed with AJAX detection + correct CSRF token',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.7',
                'date' => '2026-03-24',
                'badge' => 'success',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Proteccion de restauracion con contrasena — Restaurar un backup ahora requiere contrasena de administrador, igual que eliminar',
                            'Deteccion de nodo en replicacion — Al restaurar un backup, el sistema detecta si la base de datos de hosting (PostgreSQL) esta en modo recovery (slave). Si es asi, bloquea la restauracion de bases de datos y solo permite restaurar archivos',
                            'Preflight de transferencia — Antes de transferir un backup a un nodo remoto, se valida capacidad de disco, espacio en /tmp y limites PHP (upload_max_filesize, post_max_size) del nodo destino',
                        ],
                        'en' => [
                            'Restore password protection — Restoring a backup now requires admin password confirmation, same as deleting',
                            'Replication node detection — When restoring a backup, the system detects if the hosting database (PostgreSQL) is in recovery mode (slave). If so, it blocks database restoration and only allows file restoration',
                            'Transfer preflight check — Before transferring a backup to a remote node, validates disk capacity, /tmp space and PHP limits (upload_max_filesize, post_max_size) on the target node',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Transferencia sin recompresion — El empaquetado para transferencia ahora usa tar sin gzip (tar cf en vez de tar czf), evitando recomprimir archivos ya comprimidos. Mas rapido y mismo resultado',
                            'Nombre descriptivo en descargas — Los archivos descargados ahora incluyen el nombre de la cuenta y fecha (ej: picaliascom_2026-03-24_files.tar.gz) en vez del generico files.tar.gz',
                            'Errores de transferencia mas claros — Corregido error "HTTP 422" generico: ahora muestra el mensaje real del nodo. Si el nodo remoto no soporta preflight (version antigua), la transferencia continua sin validacion previa en vez de abortar',
                            'Compatibilidad con paneles antiguos — callNodeDirect ahora busca tanto el campo error como message en respuestas de la API de cluster, evitando errores genericos "HTTP 422"',
                        ],
                        'en' => [
                            'Transfer without recompression — Transfer packaging now uses tar without gzip (tar cf instead of tar czf), avoiding recompressing already compressed files. Faster with same result',
                            'Descriptive download names — Downloaded files now include account name and date (e.g. picaliascom_2026-03-24_files.tar.gz) instead of generic files.tar.gz',
                            'Clearer transfer errors — Fixed generic "HTTP 422" error: now shows the actual node message. If remote node does not support preflight (old version), transfer continues without pre-validation instead of aborting',
                            'Backwards compatibility with older panels — callNodeDirect now checks both error and message fields in cluster API responses, avoiding generic "HTTP 422" errors',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.6',
                'date' => '2026-03-24',
                'badge' => 'success',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Backups de bases de datos — Backup, restaurar y descargar bases de datos individuales o todas a la vez desde la pagina de Databases. Registro en tabla del panel + filesystem con reconciliacion automatica',
                            'Backups de hosting completos — Backup de cuentas de hosting con archivos (directorio completo o solo httpdocs/) y bases de datos. Worker en background con progreso en tiempo real via modal',
                            'Persistencia de progreso — Si el admin recarga la pagina durante un backup, el modal de progreso se recupera automaticamente leyendo el estado del servidor',
                            'Backups automaticos rotatorios — Cron configurable (diario/semanal, hora, alcance) que respalda TODAS las cuentas activas. Politica de retencion: N diarios + M semanales por cuenta',
                            'Exclusiones de backup — Lista configurable de directorios/archivos a excluir (node_modules, .git, *.log, etc.). Exclusiones por defecto + personalizadas',
                            'Backups remotos — Transferir backups locales a nodos remotos del cluster via API HTTPS (multipart upload). Listar, recuperar y eliminar backups en nodos remotos',
                            'Barra de progreso en transferencias — Worker en background con CURL progress callback que reporta porcentaje real de upload. El frontend hace polling y muestra progreso en tiempo real',
                            'Copia remota automatica — Opcion en auto-backups para enviar automaticamente cada backup al nodo remoto seleccionado tras completar el backup local',
                        ],
                        'en' => [
                            'Database backups — Backup, restore and download individual databases or all at once from the Databases page. Panel DB table + filesystem tracking with automatic reconciliation',
                            'Full hosting backups — Backup hosting accounts with files (full directory or httpdocs/ only) and databases. Background worker with real-time progress via modal',
                            'Progress persistence — If admin reloads the page during a backup, the progress modal automatically recovers by reading server state',
                            'Automatic rotary backups — Configurable cron (daily/weekly, time, scope) that backs up ALL active accounts. Retention policy: N daily + M weekly per account',
                            'Backup exclusions — Configurable list of directories/files to exclude (node_modules, .git, *.log, etc.). Default + custom exclusions',
                            'Remote backups — Transfer local backups to remote cluster nodes via HTTPS API (multipart upload). List, recover and delete backups on remote nodes',
                            'Transfer progress bar — Background worker with CURL progress callback reporting real upload percentage. Frontend polls and shows real-time progress',
                            'Automatic remote copy — Option in auto-backups to automatically send each backup to the selected remote node after completing the local backup',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Alertas dark-theme — Todas las alertas de exito, error y advertencia en modales usan estilos compatibles con el tema oscuro (fondo semitransparente + texto brillante) en vez de los alert-success/danger de Bootstrap',
                            'Icono de backup — Cambiado de bi-download a bi-archive para mejor representacion visual',
                            'Backup All incluye musedock_panel — El backup masivo de bases de datos ahora incluye la base del panel (puerto 5433), no solo las de hosting',
                            'Formato de fechas — Fechas en formato espanol (dd/mm/yyyy) en toda la UI de backups',
                        ],
                        'en' => [
                            'Dark-theme alerts — All success, error and warning alerts in modals now use dark-theme compatible styles (semi-transparent background + bright text) instead of Bootstrap alert-success/danger',
                            'Backup icon — Changed from bi-download to bi-archive for better visual representation',
                            'Backup All includes musedock_panel — Mass database backup now includes the panel database (port 5433), not just hosting databases',
                            'Date format — Spanish format dates (dd/mm/yyyy) across all backup UI',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.5',
                'date' => '2026-03-24',
                'badge' => 'success',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Proxy Routes (caddy-l4) — Nuevo apartado en Settings para proxy permanente SNI. Permite enrutar dominios a servidores internos (NAT/VPN/IP privada) a través de un servidor con IP pública usando TCP passthrough. Los certificados SSL los gestiona el servidor destino',
                            'Proxy HTTP puerto 80 — caddy-l4 proxea también el puerto 80 (match por HTTP Host header), permitiendo que Let\'s Encrypt HTTP-01 challenge funcione en el servidor destino sin abrir puertos a internet',
                            'Test de conectividad TCP — Botón para probar la conexión al servidor destino (IP:puerto) antes de crear la ruta proxy, con tiempo de respuesta en ms',
                            'Preview config caddy-l4 — Visualización en tiempo real de las rutas proxy generadas en formato JSON',
                            'Licencia Free/Pro para Proxy Routes — Tier Free permite 1 ruta proxy, Pro ilimitadas. Integrado con LicenseService',
                            'Election / Cadena de sucesión (Fase 4) — Campo failover_priority por servidor. Cuando hay múltiples slaves activos, solo promueve el de mayor prioridad. Evita split-brain con múltiples promociones simultáneas',
                            'Rol REPLICA (pasivo) — Nuevo rol para réplicas que solo replican DB sin promover nunca. Se reconfiguran automáticamente cuando cambia el master',
                            'Reconfigure-replication broadcast — Cuando un slave promueve a master, notifica a todos los nodos (incluidos replicas pasivos) para reapuntar su replicación PostgreSQL/MySQL al nuevo master. Con enqueue como fallback si un nodo no responde',
                            'Interface self-check (ethernet failover) — Detección automática de caída de interfaz primaria (ONO) y switch a backup (Orange NAT) leyendo /sys/class/net/{iface}/operstate',
                            'Camino A y Camino B — Dos rutas de failover ante caída de interfaz: A) master accesible → notifica al master que cambie DNS; B) master inalcanzable → el slave cambia DNS autónomamente + activa caddy-l4',
                            'Reconciliación master-slave — Flag failover_dns_changed_locally evita que el master sobreescriba cambios DNS autónomos del slave. El master consulta query-local-state al reconectar',
                            'Autodetección de interfaces de red — UI con dropdown de interfaces detectadas, autocompletado de IP, y botón Test para verificar estado',
                            'Aviso de failover no configurado — Warning prominente cuando la pestaña Failover no tiene la configuración mínima (servidores, Cloudflare, etc.)',
                            'Remote Domain Sources — Los servidores exponen /api/domains (autenticado con Bearer token). Otros servidores descubren dominios remotos automáticamente para caddy-l4, con caché local y textarea manual como fallback',
                            'Test de remote sources — Botón para probar la conectividad a cada servidor remoto y verificar cuántos dominios expone',
                            'Detección e instalación de caddy-l4 — El panel detecta si caddy-l4 está instalado y ofrece botón de instalación desde la UI',
                            'LicenseService — Sistema de gating de features para modelo freemium. Free: 1 slave + 1 proxy route. Pro: multi-slave, election, chain failover, proxy routes ilimitadas. Actualmente todo desbloqueado (modo desarrollo)',
                        ],
                        'en' => [
                            'Proxy Routes (caddy-l4) — New Settings section for permanent SNI proxy. Routes domains to internal servers (NAT/VPN/private IP) through a server with public IP using TCP passthrough. SSL certificates are managed by the destination server',
                            'HTTP port 80 proxy — caddy-l4 also proxies port 80 (HTTP Host header match), allowing Let\'s Encrypt HTTP-01 challenge to work on the destination server without opening ports to the internet',
                            'TCP connectivity test — Button to test connection to destination server (IP:port) before creating the proxy route, showing response time in ms',
                            'caddy-l4 config preview — Real-time visualization of generated proxy routes in JSON format',
                            'Free/Pro licensing for Proxy Routes — Free tier allows 1 proxy route, Pro unlimited. Integrated with LicenseService',
                            'Election / Chain of succession (Phase 4) — failover_priority field per server. When multiple active slaves exist, only the highest-priority one promotes. Prevents split-brain with simultaneous promotions',
                            'REPLICA role (passive) — New role for replicas that only replicate DB without ever promoting. Auto-reconfigures when master changes',
                            'Reconfigure-replication broadcast — When a slave promotes to master, it notifies all nodes (including passive replicas) to repoint their PostgreSQL/MySQL replication to the new master. With enqueue fallback if a node is unreachable',
                            'Interface self-check (ethernet failover) — Automatic detection of primary interface (ONO) failure and switch to backup (Orange NAT) by reading /sys/class/net/{iface}/operstate',
                            'Path A and Path B — Two failover paths on interface failure: A) master reachable → notifies master to change DNS; B) master unreachable → slave changes DNS autonomously + activates caddy-l4',
                            'Master-slave reconciliation — failover_dns_changed_locally flag prevents master from overwriting autonomous DNS changes by slave. Master queries query-local-state on reconnect',
                            'Network interface autodetection — UI with detected interface dropdown, IP autocomplete, and Test button to verify status',
                            'Failover not configured warning — Prominent warning when Failover tab lacks minimum configuration (servers, Cloudflare, etc.)',
                            'Remote Domain Sources — Servers expose /api/domains (authenticated with Bearer token). Other servers auto-discover remote domains for caddy-l4, with local cache and manual textarea as fallback',
                            'Remote sources test — Button to test connectivity to each remote server and verify how many domains it exposes',
                            'caddy-l4 detection and installation — Panel detects if caddy-l4 is installed and offers one-click installation from the UI',
                            'LicenseService — Feature gating system for freemium model. Free: 1 slave + 1 proxy route. Pro: multi-slave, election, chain failover, unlimited proxy routes. Currently all unlocked (development mode)',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'caddy-l4 config unificada — generateCaddyL4Config() ahora genera rutas en 3 niveles de prioridad: 1) Proxy permanente (siempre activo), 2) Failover emergencia (solo en caída), 3) Fallback local',
                            'Puerto 80 en caddy-l4 — El bloque http_redirect ahora incluye rutas por HTTP Host para dominios proxy además del fallback a localhost:8080',
                            'Failover worker — Paso 0 de interface self-check antes de health checks. Election con shouldPromote() que recopila IPs caídas y solo promueve si es el candidato de mayor prioridad',
                            'Cluster worker — Reconciliación automática: cuando el master reconecta con un slave que estuvo offline, consulta su estado local para detectar cambios DNS autónomos',
                            'UI de servidores failover — Nueva columna de prioridad, rol replica en dropdown, explicación de roles y prioridades',
                            'Sección caddy-l4 mejorada — Detección automática de binario, warning cuando no está instalado, botón de instalación',
                            'Sección de dominios remotos — Tabla de servidores remotos con nombre/URL/token, botón probar conexión, dominios manuales como fallback',
                        ],
                        'en' => [
                            'Unified caddy-l4 config — generateCaddyL4Config() now generates routes in 3 priority levels: 1) Permanent proxy (always active), 2) Emergency failover (only on failure), 3) Local fallback',
                            'Port 80 in caddy-l4 — http_redirect block now includes HTTP Host routes for proxy domains in addition to localhost:8080 fallback',
                            'Failover worker — Step 0 interface self-check before health checks. Election with shouldPromote() that collects down IPs and only promotes if highest-priority candidate',
                            'Cluster worker — Automatic reconciliation: when master reconnects to a slave that was offline, queries its local state to detect autonomous DNS changes',
                            'Failover servers UI — New priority column, replica role in dropdown, role and priority explanation',
                            'Improved caddy-l4 section — Automatic binary detection, warning when not installed, installation button',
                            'Remote domains section — Remote server table with name/URL/token, test connection button, manual domains as fallback',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.4',
                'date' => '2026-03-24',
                'badge' => 'success',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Endpoint /api/health — Health check profundo que verifica Caddy, PostgreSQL (5432+5433 con query real), MySQL (3306), disco y carga del sistema; devuelve HTTP 200 o 503 con severity (critical/warning/ok)',
                            'Failover Worker (cron cada minuto) — Health checks automáticos con contadores consecutivos: N fallos critical → DOWN, M checks OK → RECOVERED. Los warnings notifican pero NO disparan failover',
                            'Modo semiauto — Detecta caídas y notifica al admin sin ejecutar transiciones automáticas; el admin decide cuándo actuar',
                            'Modo auto — Detecta caídas, ejecuta transición DNS + auto-promote del slave a master cuando el master original cae',
                            'Failback inteligente con resync por pasos — Estados granulares: pending → syncing_db → syncing_files → syncing_certs → completed. Si un paso falla (failed:syncing_files), el failback se BLOQUEA hasta que el admin resuelva',
                            'Resync obligatorio en cualquier modo — El resync de datos se ejecuta automáticamente al detectar recuperación, independiente del modo (manual/semi/auto). El admin solo decide cuándo cambiar DNS',
                            'Monitorización MySQL — Nuevo check para MySQL (3306) con query real, severidad configurable por el admin',
                            'Umbrales de severidad configurables — Disco (% critical/warning), carga (multiplicador × cores), y severidad por servicio (Caddy, PG Hosting, PG Panel, MySQL) ajustables desde la UI',
                        ],
                        'en' => [
                            '/api/health endpoint — Deep health check verifying Caddy, PostgreSQL (5432+5433 with real query), MySQL (3306), disk and system load; returns HTTP 200 or 503 with severity (critical/warning/ok)',
                            'Failover Worker (cron every minute) — Automatic health checks with consecutive counters: N critical failures → DOWN, M OK checks → RECOVERED. Warnings notify but do NOT trigger failover',
                            'Semiauto mode — Detects failures and notifies admin without executing automatic transitions; admin decides when to act',
                            'Auto mode — Detects failures, executes DNS transition + auto-promote slave to master when original master goes down',
                            'Intelligent failback with step-by-step resync — Granular states: pending → syncing_db → syncing_files → syncing_certs → completed. If any step fails (failed:syncing_files), failback is BLOCKED until admin resolves',
                            'Mandatory resync in any mode — Data resync runs automatically on recovery detection, regardless of mode (manual/semi/auto). Admin only decides when to switch DNS',
                            'MySQL monitoring — New check for MySQL (3306) with real query, admin-configurable severity',
                            'Configurable severity thresholds — Disk (critical/warning %), load (multiplier × cores), and per-service severity (Caddy, PG Hosting, PG Panel, MySQL) adjustable from the UI',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Health checks con severity — Distingue entre critical (dispara failover), warning (notifica) e info (solo log). Cada servicio tiene su severidad configurable',
                            'Integración Failover ↔ Cluster — El failover ISP y el cluster master/slave ahora están conectados: failover cambia DNS + promote automático, failback hace resync + demote',
                            'UI de umbrales — Nueva sección en Settings > Cluster > Failover con controles para ajustar todos los umbrales de health checks y severidad por servicio',
                            'Cron en instalador — failover-worker.php se instala automáticamente en nuevas instalaciones, updates y repairs via install.sh',
                        ],
                        'en' => [
                            'Health checks with severity — Distinguishes between critical (triggers failover), warning (notifies) and info (log only). Each service has configurable severity',
                            'Failover ↔ Cluster integration — ISP failover and master/slave cluster are now connected: failover changes DNS + auto-promote, failback does resync + demote',
                            'Thresholds UI — New section in Settings > Cluster > Failover with controls to adjust all health check thresholds and per-service severity',
                            'Cron in installer — failover-worker.php is automatically installed on new installs, updates and repairs via install.sh',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.3',
                'date' => '2026-03-24',
                'badge' => 'success',
                'changes' => [
                    'new' => [
                        'es' => [
                            'Multi-ISP Failover (Fase 1) — Sistema completo de redundancia DNS entre múltiples servidores e ISPs con 4 estados: Normal, Degradado, Primarios Caídos y Emergencia',
                            'Servidores dinámicos — Tabla flexible para configurar cualquier número de servidores Primary, Failover y Backup con nombres personalizados, cualquier proveedor',
                            'Integración Cloudflare — Gestión multi-cuenta de tokens API con verificación de zonas; cambio automático de registros DNS A/CNAME durante failover',
                            'caddy-l4 — Generador de configuración para proxy SNI en modo emergencia; preview en tiempo real del JSON generado',
                            'Health checks — Comprobación de estado de todos los servidores con umbrales configurables (intervalo, timeout, caídas para DOWN, checks para UP)',
                            'Acciones manuales de failover — Failover parcial, primarios caídos, emergencia y failback con confirmación por contraseña',
                            'Widget de failover en Dashboard — Muestra estado actual y servidores con sus roles dinámicamente',
                            'Endpoint AJAX save-setting — Permite guardar ajustes individuales del cluster sin recargar (auto-failover toggle)',
                        ],
                        'en' => [
                            'Multi-ISP Failover (Phase 1) — Complete DNS redundancy system across multiple servers and ISPs with 4 states: Normal, Degraded, Primaries Down and Emergency',
                            'Dynamic servers — Flexible table to configure any number of Primary, Failover and Backup servers with custom names, any provider',
                            'Cloudflare integration — Multi-account API token management with zone verification; automatic DNS A/CNAME record switching during failover',
                            'caddy-l4 — Configuration generator for SNI proxy in emergency mode; real-time JSON config preview',
                            'Health checks — Server health monitoring with configurable thresholds (interval, timeout, failures for DOWN, checks for UP)',
                            'Manual failover actions — Partial failover, primaries down, emergency and failback with password confirmation',
                            'Dashboard failover widget — Shows current state and servers with their roles dynamically',
                            'AJAX save-setting endpoint — Allows saving individual cluster settings without reload (auto-failover toggle)',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Reorganización del tab Failover — Tres secciones claras: Operaciones (estado + acciones), Infraestructura (servidores + Cloudflare) y Ajustes (config + caddy-l4)',
                            'Promote/Demote movido al tab Estado — Junto al estado del cluster donde corresponde, con auto-failover toggle integrado',
                            'Banner explicativo en Failover — Diagrama visual del flujo de estados, explicación de roles (Primary/Failover/Backup), requisitos de IP pública y NAT',
                            'Eliminada card redundante de Alertas Slave — Notificaciones email/telegram ya se gestionan en Settings > Notifications',
                        ],
                        'en' => [
                            'Failover tab reorganization — Three clear sections: Operations (status + actions), Infrastructure (servers + Cloudflare) and Settings (config + caddy-l4)',
                            'Promote/Demote moved to Estado tab — Next to cluster status where it belongs, with integrated auto-failover toggle',
                            'Explanatory banner in Failover — Visual state flow diagram, role explanation (Primary/Failover/Backup), public IP and NAT requirements',
                            'Removed redundant Slave Alerts card — Email/telegram notifications already managed in Settings > Notifications',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.2',
                'date' => '2026-03-23',
                'badge' => 'primary',
                'changes' => [
                    'fixed' => [
                        'es' => [
                            'Session key en standby de nodos — Corregido $_SESSION[admin_id] inexistente por $_SESSION[panel_user][id] que impedia poner nodos en standby (error de contraseña)',
                            'Badges de actualizacion persistentes — Los badges "nueva version disponible" ya no persisten tras actualizar; update.sh limpia los flags en BD y getCachedUpdateInfo compara version real vs remota',
                            'Codigos ANSI en actualizador web — Eliminados caracteres de escape de color ([0;36m, etc.) cuando update.sh se ejecuta desde el panel web en vez de terminal',
                            'git pull bloqueado por storage/.monitor_last.json — update.sh ahora hace git checkout de archivos locales modificados antes del pull para evitar conflictos',
                        ],
                        'en' => [
                            'Session key in node standby — Fixed non-existent $_SESSION[admin_id] to $_SESSION[panel_user][id] which prevented putting nodes in standby (password error)',
                            'Persistent update badges — "New version available" badges no longer persist after updating; update.sh clears DB flags and getCachedUpdateInfo compares actual vs remote version',
                            'ANSI codes in web updater — Removed color escape characters ([0;36m, etc.) when update.sh runs from panel web instead of terminal',
                            'git pull blocked by storage/.monitor_last.json — update.sh now checks out locally modified files before pull to avoid conflicts',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Dashboard diferencia nodo caido vs standby — Banner amarillo con icono de pausa para standby, rojo para caido realmente; muestra tiempo en standby, motivo y boton "Reactivar"',
                            'Alertas de slave con escalacion — El slave ya no spamea emails cada 5 min cuando el master no responde; escalacion progresiva: inmediata, luego 1h, 6h y diaria',
                            'Slave en standby no alerta — Si el slave esta en modo standby, omite la comprobacion de heartbeat del master',
                        ],
                        'en' => [
                            'Dashboard differentiates down vs standby nodes — Yellow banner with pause icon for standby, red for actually down; shows standby duration, reason and "Reactivate" button',
                            'Slave alerts with escalation — Slave no longer spams emails every 5 min when master is unresponsive; progressive escalation: immediate, then 1h, 6h and daily',
                            'Standby slave skips alerts — If slave is in standby mode, it skips master heartbeat checks entirely',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.1',
                'date' => '2026-03-21',
                'badge' => 'primary',
                'changes' => [
                    'improved' => [
                        'es' => [
                            'Optimizacion de lsyncd para reducir consumo de CPU — maxProcesses reducido de 4 a 2, delay aumentado de 5s a 15s para agrupar mas cambios por batch',
                            'Wrapper rsync-nice — Todos los rsync de lsyncd se ejecutan con nice -n 15 e ionice -c2 -n7 (prioridad baja de CPU e I/O) para evitar picos de CPU',
                            'Exclusiones por defecto en lsyncd — Se excluyen automaticamente .vscode-server, .claude, .git, node_modules, storage/logs, storage/framework/cache, sessions y views',
                            'Graficos de monitoring con picos reales en rangos largos — Los rangos 7d/30d/1y ahora usan max_val (picos reales) en vez de avg_val para preservar los valores maximos',
                            'Graficos de barras para rangos diarios — Los rangos 30d y 1y muestran barras finas en vez de lineas para no dar impresion de trafico constante cuando son picos puntuales',
                            'Lineas separadoras de dia en graficos 7d — Lineas verticales punteadas en medianoche para separar visualmente los dias',
                            'Linea de media en rangos 7d — Linea punteada adicional mostrando el valor promedio junto al valor pico para mejor contexto',
                            'Etiquetas de eje X adaptadas por rango — 1h-24h muestra hora:minuto, 7d muestra dia, 30d muestra dia+mes, 1y muestra mes+año',
                            'Snapshot de red en alertas NET_HIGH — Las alertas de red alta ahora incluyen conexiones TCP activas, procesos, dominios asociados e IPs via ss -tnp y DNS inverso',
                            'Comandos completos de procesos en alertas — ps aux ww en vez de ps aux para mostrar lineas de comando sin truncar en emails y detalles del panel',
                        ],
                        'en' => [
                            'lsyncd optimization to reduce CPU usage — maxProcesses reduced from 4 to 2, delay increased from 5s to 15s to batch more changes',
                            'rsync-nice wrapper — All lsyncd rsync operations run with nice -n 15 and ionice -c2 -n7 (low CPU and I/O priority) to prevent CPU spikes',
                            'Default lsyncd exclusions — Automatically excludes .vscode-server, .claude, .git, node_modules, storage/logs, storage/framework/cache, sessions and views',
                            'Monitoring charts with real peaks in long ranges — 7d/30d/1y ranges now use max_val (real peaks) instead of avg_val to preserve maximum values',
                            'Bar charts for daily ranges — 30d and 1y ranges show thin bars instead of lines to avoid implying constant traffic from point-in-time peaks',
                            'Day separator lines in 7d charts — Dotted vertical lines at midnight to visually separate days',
                            'Average line in 7d ranges — Additional dashed line showing average value alongside peak value for better context',
                            'X-axis labels adapted per range — 1h-24h shows hour:minute, 7d shows day, 30d shows day+month, 1y shows month+year',
                            'Network snapshot in NET_HIGH alerts — High network alerts now include active TCP connections, processes, associated domains and IPs via ss -tnp and reverse DNS',
                            'Full process commands in alerts — ps aux ww instead of ps aux to show untruncated command lines in emails and panel details',
                        ],
                    ],
                    'added' => [
                        'es' => [
                            'Regeneracion automatica de lsyncd via cluster-worker — Flag storage/lsyncd-regen.flag permite regenerar y recargar la configuracion de lsyncd sin acceso directo a root',
                        ],
                        'en' => [
                            'Automatic lsyncd regeneration via cluster-worker — Flag storage/lsyncd-regen.flag allows regenerating and reloading lsyncd config without direct root access',
                        ],
                    ],
                ],
            ],
            [
                'version' => '1.0.0',
                'date' => '2026-03-20',
                'badge' => 'primary',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Servidor de mail integrado — Instalacion completa de Postfix, Dovecot, OpenDKIM y Rspamd directamente en el servidor master o en nodos remotos del cluster',
                            'Setup de mail local — Opcion "Instalar en este servidor" que ejecuta los 10 pasos de configuracion localmente via nohup, sin necesidad de nodo remoto',
                            'Setup de mail en nodo remoto — Opcion "Instalar en nodo remoto" que envia la configuracion al nodo via API del cluster',
                            'Progreso de instalacion en tiempo real — Vista con los 10 pasos, barra de progreso, tiempo transcurrido, detalle de errores y cola de log en vivo (polling cada 3s)',
                            'Hostnames unicos por nodo de mail — Cada nodo de mail requiere un FQDN unico (ej. mail1.musedock.com), validado contra BD y settings, con indice unico parcial',
                            'Columna mail_hostname en tabla de nodos — Visible en Cluster > Nodes con indicador de advertencia si el servicio de mail esta activo pero sin hostname asignado',
                            'Seccion de mail en vista de hosting individual — Muestra buzones, aliases, cuota, uso con alerta al >85%, estado y enlace para crear cuentas',
                            'Boton "Activar correo" en hosting — Enlace directo a crear dominio de mail desde la vista del hosting individual',
                            'Estado deshabilitado de mail — Mensaje informativo cuando no hay servidor de mail configurado en el panel',
                            'Suspension de mail al suspender hosting — Checkbox en el dialogo de suspension para suspender simultaneamente el dominio de mail y todos sus buzones',
                            'Eliminacion de mail al eliminar hosting — Checkbox en el dialogo de eliminacion para borrar el dominio de mail asociado (con advertencia de buzones activos)',
                            'Reactivacion automatica de mail — Al reactivar un hosting, se reactivan automaticamente el dominio de mail y sus cuentas si estaban suspendidos',
                            'Metricas de disco en monitoring — Recoleccion de uso (%) y throughput I/O (lectura/escritura bytes/s) para cada disco fisico del sistema',
                            'Tarjetas de disco en dashboard — Stat cards con dispositivo, punto de montaje, usado/total/libre y barra de progreso con colores por nivel (verde/amarillo/rojo)',
                            'Graficos de disco — Grafico de uso porcentual y grafico de I/O (Read/Write) con selector de disco y rangos temporales (1h a 1y)',
                            'Alerta DISK_HIGH — Notificacion cuando un disco supera el umbral configurable (default 90%), con threshold ajustable en Alert Settings',
                            'Info de disco en todas las alertas — Cada alerta (CPU, RAM, GPU, NET, DISK) incluye el estado completo de todos los discos del sistema en los detalles',
                            'Modal de detalles de alerta — Click en cualquier alerta del panel abre un modal con hora, mensaje, valor y lista completa de procesos + discos al momento de la alerta',
                            'Comandos completos en alertas — Las notificaciones por email y los detalles en panel muestran la linea de comando completa de los procesos (sin truncar)',
                            'Next Steps en el instalador — El instalador muestra pasos siguientes al finalizar (configurar mail, cluster y replicacion desde el panel)',
                        ],
                        'en' => [
                            'Integrated mail server — Full installation of Postfix, Dovecot, OpenDKIM and Rspamd directly on master server or on remote cluster nodes',
                            'Local mail setup — "Install on this server" option that runs all 10 configuration steps locally via nohup, no remote node needed',
                            'Remote mail setup — "Install on remote node" option that sends configuration to the node via cluster API',
                            'Real-time installation progress — View with 10 steps, progress bar, elapsed time, error details and live log tail (polling every 3s)',
                            'Unique hostnames per mail node — Each mail node requires a unique FQDN (e.g. mail1.musedock.com), validated against DB and settings, with partial unique index',
                            'mail_hostname column in nodes table — Visible in Cluster > Nodes with warning indicator if mail service is active but no hostname assigned',
                            'Mail section in individual hosting view — Shows mailboxes, aliases, quota, usage with alert at >85%, status and link to create accounts',
                            '"Enable mail" button in hosting — Direct link to create mail domain from individual hosting view',
                            'Mail disabled state — Informational message when no mail server is configured in the panel',
                            'Mail suspension when suspending hosting — Checkbox in suspension dialog to simultaneously suspend mail domain and all mailboxes',
                            'Mail deletion when deleting hosting — Checkbox in deletion dialog to delete associated mail domain (with active mailbox warning)',
                            'Automatic mail reactivation — When reactivating a hosting, mail domain and accounts are automatically reactivated if they were suspended',
                            'Disk metrics in monitoring — Collection of usage (%) and I/O throughput (read/write bytes/s) for each physical disk on the system',
                            'Disk cards in dashboard — Stat cards with device, mount point, used/total/free and color-coded progress bar (green/yellow/red)',
                            'Disk charts — Usage percentage chart and I/O chart (Read/Write) with disk selector and time ranges (1h to 1y)',
                            'DISK_HIGH alert — Notification when a disk exceeds configurable threshold (default 90%), adjustable in Alert Settings',
                            'Disk info in all alerts — Every alert (CPU, RAM, GPU, NET, DISK) includes full disk status in details',
                            'Alert details modal — Click on any alert in the panel opens a modal with time, message, value and full process + disk list at time of alert',
                            'Full commands in alerts — Email notifications and panel details show complete process command lines (no truncation)',
                            'Next Steps in installer — Installer shows next steps after completion (configure mail, cluster and replication from panel)',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'getDnsRecords() devolviendo localhost como MX para dominios locales — Ahora usa la IP publica del servidor y el mail_local_hostname configurado',
                            'Mensajes de error en mail-setup-run.php mencionando "replica" en modo local — Mensajes adaptados para no mencionar replicas cuando se instala localmente',
                            'Operaciones de MailService con mail_node_id NULL — Todas las operaciones (crear/eliminar dominio, crear/actualizar/eliminar cuenta, rotar password) ahora funcionan correctamente en modo local sin intentar llamar a ClusterService con node_id null',
                        ],
                        'en' => [
                            'getDnsRecords() returning localhost as MX for local domains — Now uses server public IP and configured mail_local_hostname',
                            'Error messages in mail-setup-run.php mentioning "replica" in local mode — Messages adapted to not mention replicas when installing locally',
                            'MailService operations with NULL mail_node_id — All operations (create/delete domain, create/update/delete account, rotate password) now work correctly in local mode without trying to call ClusterService with null node_id',
                        ],
                    ],
                ],
            ],
            [
                'version' => '0.7.8',
                'date' => '2026-03-18',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Modo de sincronizacion lsyncd — Nueva opcion en Cluster > Archivos para elegir entre rsync periodico o lsyncd (tiempo real con inotify y delay de 5s)',
                            'Instalacion y gestion de lsyncd desde el panel — Botones para instalar, iniciar, detener, recargar y ver estado de lsyncd directamente desde la interfaz',
                            'Modo standby/mantenimiento por nodo — Boton para pausar toda sincronizacion, cola y alertas de un nodo especifico con password de admin y campo de motivo',
                            'Sincronizacion completa de /var/www/vhosts/ — Tanto rsync periodico como lsyncd sincronizan todo el directorio de vhosts, no solo los hostings registrados',
                            'Explorador visual de exclusiones — Modal con arbol de directorios y checkboxes para excluir rutas especificas del sync (ademas de patrones)',
                            'Actualizacion remota de disco — Calcula disk_used_mb en el slave via SSH tras cada sync y actualiza ambas bases de datos',
                            'Comprobacion independiente de streaming por motor — PostgreSQL y MySQL se verifican por separado para dumps, evitando que uno bloquee al otro',
                            'Indicador de motor gestionado por streaming — En la seccion de dumps, los motores con replicacion activa muestran enlace a la configuracion de streaming en vez del checkbox',
                            'Nota informativa de tareas independientes — Info box explicando que SSL, credenciales y dumps se ejecutan en cada intervalo independientemente del modo de archivos',
                        ],
                        'en' => [
                            'lsyncd sync mode — New option in Cluster > Files to choose between periodic rsync or lsyncd (real-time with inotify and 5s delay)',
                            'lsyncd install and management from panel — Buttons to install, start, stop, reload and view lsyncd status directly from the UI',
                            'Node standby/maintenance mode — Button to pause all sync, queue and alerts for a specific node with admin password and reason field',
                            'Full /var/www/vhosts/ sync — Both periodic rsync and lsyncd mirror the entire vhosts directory, not just registered hostings',
                            'Visual exclusion browser — Modal with directory tree and checkboxes to exclude specific paths from sync (in addition to patterns)',
                            'Remote disk usage update — Calculates disk_used_mb on slave via SSH after each sync and updates both databases',
                            'Independent streaming check per engine — PostgreSQL and MySQL are checked separately for dumps, preventing one from blocking the other',
                            'Engine managed by streaming indicator — In the dumps section, engines with active replication show a link to streaming config instead of the checkbox',
                            'Independent tasks info note — Info box explaining that SSL, credentials and dumps run on each interval regardless of file sync mode',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Sync manual independiente del modo — El boton de sincronizacion manual funciona siempre (rsync directo) independientemente de si lsyncd esta activo, respetando exclusiones',
                            'Worker de filesync consciente de standby — El worker omite nodos en standby pero permite acumular cola para cuando se reactiven',
                            'Worker de cluster silencia alertas en standby — No envia notificaciones de nodo caido para nodos marcados en mantenimiento',
                        ],
                        'en' => [
                            'Manual sync independent of mode — Manual sync button always works (direct rsync) regardless of whether lsyncd is active, respecting exclusions',
                            'Filesync worker standby-aware — Worker skips standby nodes but allows queue items to accumulate for when they are reactivated',
                            'Cluster worker silences standby alerts — Does not send offline notifications for nodes marked in maintenance',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Monitor de red mostraba valores planos — El archivo de contadores en /tmp/ no se actualizaba (owner incorrecto), causando que elapsed fuera de horas en vez de 30s y diluyendo todos los rates de red',
                            'Archivo de contadores movido a storage/ — Cambiado de /tmp/musedock_monitor_last.json a storage/.monitor_last.json para evitar problemas de permisos entre usuarios',
                            'Contadores se guardan antes del INSERT — file_put_contents movido antes de las operaciones de BD para garantizar datos frescos incluso si la BD falla',
                            'Database::execute() inexistente — Corregido a Database::query() en el worker de filesync',
                            'Sync de disco del slave incorrecto — El rsync solo sincronizaba /httpdocs en vez de todo el vhost root, causando discrepancias de disco',
                        ],
                        'en' => [
                            'Network monitor showed flat values — Counter file in /tmp/ was not updating (wrong owner), causing elapsed to be hours instead of 30s, diluting all network rates',
                            'Counter file moved to storage/ — Changed from /tmp/musedock_monitor_last.json to storage/.monitor_last.json to avoid permission issues between users',
                            'Counters saved before INSERT — file_put_contents moved before DB operations to guarantee fresh data even if DB fails',
                            'Non-existent Database::execute() — Fixed to Database::query() in filesync worker',
                            'Slave disk sync incorrect — rsync only synced /httpdocs instead of entire vhost root, causing disk discrepancies',
                        ],
                    ],
                ],
            ],
            [
                'version' => '0.7.7',
                'date' => '2026-03-18',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Top procesos en alertas — Las notificaciones de CPU/RAM/GPU incluyen los 5 procesos que mas consumen al dispararse la alerta',
                            'Importar hosting huerfano con cluster sync — Al importar un hosting existente se encola automaticamente la replicacion a nodos slave',
                            'Auto-deteccion de bases de datos al importar — Detecta automaticamente las bases de datos PostgreSQL (por owner) y MySQL (por prefijo) asociadas al hosting importado',
                            'Asociar base de datos externa — Boton "Asociar" en /databases para vincular bases de datos huerfanas a cuentas de hosting con auto-deteccion de owner',
                            'Boton "Probar conexion SSH" en migraciones — Permite testear la conexion SSH de forma independiente sin iniciar la migracion',
                            'Destino local editable en migraciones — Campo para especificar ruta de destino local con validacion de seguridad (debe estar dentro del home del usuario)',
                            'Cascada de descarga en migraciones — Intenta HTTPS dominio → HTTPS host SSH → HTTP dominio → HTTP host SSH → SCP directo como ultimo recurso',
                            'Cluster sync en edicion de hosting — Al editar document_root, PHP version, shell o quota en el master se sincroniza automaticamente a los slaves',
                            'Accion update_hosting_full en cluster — Nueva accion de sync que actualiza document_root (con creacion de directorio y ruta Caddy), PHP version, shell y quota en el slave',
                            'SSL cert sync robusto — Sincronizacion de certificados Caddy entre nodos sin depender de permisos del proceso PHP (rsync directo)',
                        ],
                        'en' => [
                            'Top processes in alerts — CPU/RAM/GPU alert notifications now include the top 5 consuming processes when the alert fires',
                            'Import orphan hosting with cluster sync — Importing an existing hosting automatically enqueues replication to slave nodes',
                            'Auto-detect databases on import — Automatically detects PostgreSQL databases (by owner) and MySQL databases (by username prefix) associated with the imported hosting',
                            'Associate external database — "Associate" button on /databases to link orphan databases to hosting accounts with owner auto-detection',
                            'Standalone SSH test button in migrations — Test SSH connection independently without starting the migration',
                            'Editable local destination in migrations — Field to specify local target path with security validation (must be within user home)',
                            'Download cascade in migrations — Tries HTTPS domain → HTTPS SSH host → HTTP domain → HTTP SSH host → direct SCP as last resort',
                            'Cluster sync on hosting edit — Editing document_root, PHP version, shell or quota on master automatically syncs to slaves',
                            'update_hosting_full cluster action — New sync action that updates document_root (with directory creation and Caddy route), PHP version, shell and quota on the slave',
                            'Robust SSL cert sync — Caddy certificate sync between nodes without depending on PHP process permissions (direct rsync)',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Timeouts en descarga de migraciones — wget con connect-timeout=30s, read-timeout=60s, deteccion de estancamiento (60s sin progreso) y timeout global de 10 minutos',
                            'Filesync sin exclusiones — Eliminadas todas las exclusiones de rsync para copia fiel entre master y slave',
                            'findCaddyCertDir tolerante a permisos — Detecta directorio de certificados Caddy incluso cuando el proceso PHP no puede leer el directorio (confia en la ruta por defecto si Caddy esta corriendo)',
                        ],
                        'en' => [
                            'Migration download timeouts — wget with connect-timeout=30s, read-timeout=60s, stall detection (60s no progress) and 10-minute global timeout',
                            'Filesync without exclusions — Removed all rsync exclusions for faithful copy between master and slave',
                            'findCaddyCertDir permission-tolerant — Detects Caddy certificate directory even when PHP process cannot read it (trusts default path if Caddy is running)',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'CSRF en verificacion de destino local — Corregido hang infinito al verificar destino local por falta de _csrf_token en la peticion fetch',
                            'Panel bloqueado por wget — El servidor PHP single-thread se bloqueaba con descargas wget estancadas. Ahora se fuerza terminacion con proc_terminate tras timeout',
                            'Descarga desde host incorrecto — Las migraciones descargaban el backup desde el dominio (detras de Cloudflare/Laravel = 404) en vez del host SSH directo',
                            'Modal de migracion reaparecia — El modal de migracion se reabria desde localStorage al recargar pagina. Limpieza de estado al completar/abortar',
                        ],
                        'en' => [
                            'CSRF on local destination check — Fixed infinite hang when verifying local destination due to missing _csrf_token in fetch request',
                            'Panel blocked by wget — PHP single-thread server was blocked by stalled wget downloads. Now forces termination with proc_terminate after timeout',
                            'Download from wrong host — Migrations downloaded backup from domain (behind Cloudflare/Laravel = 404) instead of direct SSH host',
                            'Migration modal reappeared — Migration modal reopened from localStorage on page reload. State cleanup on complete/abort',
                        ],
                    ],
                ],
            ],
            [
                'version' => '0.7.6',
                'date' => '2026-03-17',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Alertas escalonadas para nodos caidos — Intervalo progresivo: 1min, 5min, 15min, 30min, 45min, 1h, 2h, 4h, 8h, 12h en vez de alertar cada minuto',
                            'Silenciar alertas por nodo — Boton para silenciar alertas de un nodo especifico (mantenimiento programado). Se reactivan automaticamente al recuperarse el nodo',
                            'Notificacion de recuperacion — Cuando un nodo vuelve online se envia aviso con el tiempo total que estuvo caido',
                            'Banner de nodos caidos en Dashboard — Alerta roja prominente con tabla de nodos offline, tiempo caido y controles de silenciar/reactivar',
                            'Controles de alertas en Cluster > Nodos — Columna "Alertas" con estado (Activas/Silenciadas) y botones silenciar/reactivar por nodo',
                            'Modal "Ver Estado" instantaneo — El modal abre al momento con datos de la DB y verifica la conexion en vivo en paralelo con spinner',
                            'Endpoint ping individual — GET /settings/cluster/ping-node para verificar un solo nodo sin bloquear',
                            'Confirmacion con password para eliminar nodo — El modal de eliminar nodo ahora pide contraseña de admin y explica que solo desvincula (no borra datos remotos)',
                        ],
                        'en' => [
                            'Escalating alerts for offline nodes — Progressive interval: 1min, 5min, 15min, 30min, 45min, 1h, 2h, 4h, 8h, 12h instead of alerting every minute',
                            'Mute alerts per node — Button to silence alerts for a specific node (scheduled maintenance). Auto-reactivates when node recovers',
                            'Recovery notification — When a node comes back online, a notification is sent with total downtime',
                            'Offline nodes banner on Dashboard — Prominent red alert with table of offline nodes, downtime and mute/unmute controls',
                            'Alert controls in Cluster > Nodes — "Alerts" column with status (Active/Muted) and mute/unmute buttons per node',
                            'Instant "View Status" modal — Modal opens immediately with DB data and verifies live connection in parallel with spinner',
                            'Individual ping endpoint — GET /settings/cluster/ping-node to check a single node without blocking',
                            'Password confirmation to delete node — Delete node modal now requires admin password and explains it only unlinks (does not delete remote data)',
                        ],
                    ],
                    'improved' => [
                        'es' => [
                            'Cards de Dashboard con misma altura — Las stat-cards de CPU, RAM, Disco y Hosting Accounts ahora se alinean uniformemente',
                            'Cards de Monitoring con misma altura — Las stat-cards de Health, Alerts, Network, CPU, RAM y GPU ahora se alinean uniformemente',
                        ],
                        'en' => [
                            'Dashboard cards equal height — CPU, RAM, Disk and Hosting Accounts stat-cards now align uniformly',
                            'Monitoring cards equal height — Health, Alerts, Network, CPU, RAM and GPU stat-cards now align uniformly',
                        ],
                    ],
                ],
            ],
            [
                'version' => '0.7.5',
                'date' => '2026-03-17',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Alert Settings — Panel colapsable en Monitoring para configurar thresholds de CPU, RAM, red, GPU temp y GPU util. Valor 0 = alerta desactivada',
                            'Clear All Alerts — Boton para borrar todas las alertas del host actual con confirmacion',
                            'Database Timezone fix — El reinicio de PostgreSQL/MySQL al corregir timezone se hace en background para no romper la pagina',
                            'MySQL timezone real — Detecta offset real con TIMEDIFF cuando MySQL usa SYSTEM timezone',
                        ],
                        'en' => [
                            'Alert Settings — Collapsible panel in Monitoring to configure CPU, RAM, network, GPU temp and GPU util thresholds. Value 0 = alert disabled',
                            'Clear All Alerts — Button to delete all alerts for the current host with confirmation',
                            'Database Timezone fix — PostgreSQL/MySQL restart after timezone fix runs in background to avoid breaking the page',
                            'MySQL timezone real — Detects real offset with TIMEDIFF when MySQL uses SYSTEM timezone',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'CSRF en acknowledge — Corregido nombre de session key csrf_token → _csrf_token en el JS de monitoring',
                            'Threshold 0 desactiva alertas — Poner un threshold a 0 ahora desactiva esa alerta en vez de disparar siempre',
                        ],
                        'en' => [
                            'CSRF in acknowledge — Fixed session key name csrf_token → _csrf_token in monitoring JS',
                            'Threshold 0 disables alerts — Setting a threshold to 0 now disables that alert instead of always triggering',
                        ],
                    ],
                ],
            ],
            [
                'version' => '0.7.4',
                'date' => '2026-03-17',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Auto-deteccion de interfaces de red — Detecta automaticamente interfaces fisicas y WireGuard (eno1, eth0, enp0s3, wg0, etc.). Si las configuradas no existen, auto-detecta las reales',
                            'IP en tarjetas de red — Cada tarjeta de interfaz muestra su direccion IP (ej. 213.201.21.156/29, 10.10.70.156/24)',
                            'Nombre de GPU en graficas — Las graficas de GPU muestran el modelo (ej. RTX 3090 Ti) en el titulo y en la leyenda',
                            'GPU Health en System Health — Detecta GPUs NVIDIA, muestra estado de cada una (driver, VRAM, temp, util, power), alerta errores de hardware via dmesg/nvidia-smi, detecta GPUs caidas desde lspci',
                            'Database Timezone en System Health — Verifica si PostgreSQL y MySQL estan en UTC. Boton "Set UTC" para corregir automaticamente el timezone y reiniciar el servicio',
                        ],
                        'en' => [
                            'Auto-detect network interfaces — Detects physical and WireGuard interfaces (eno1, eth0, enp0s3, wg0, etc.). Falls back to auto-detect if configured ones don\'t exist',
                            'IP on network cards — Each interface card shows its IP address (e.g. 213.201.21.156/29, 10.10.70.156/24)',
                            'GPU name in charts — GPU charts show model name (e.g. RTX 3090 Ti) in headers and dataset legends',
                            'GPU Health in System Health — Detects NVIDIA GPUs, shows per-GPU status (driver, VRAM, temp, util, power), alerts hardware errors via dmesg/nvidia-smi, detects failed GPUs from lspci',
                            'Database Timezone in System Health — Checks if PostgreSQL and MySQL are set to UTC. "Set UTC" button to auto-fix timezone and restart the service',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'update.sh systemd — Corregido placeholder __PANEL_PORT__ por __PANEL_INTERNAL_PORT__ que causaba 502 Bad Gateway',
                            'update.sh auto-relaunch — Si update.sh cambia durante git pull, se re-ejecuta con la version nueva automaticamente',
                            'GPU multi-host — detectGpus() consulta la base de datos para hosts remotos en vez de nvidia-smi local',
                            'Update banner — Comprueba GitHub automaticamente si no hay cache o ha expirado',
                            'Interfaces de red en remoto — Servidores con interfaces distintas a eth0 (ej. eno1) funcionan sin configuracion manual',
                            'GPU duplicada en Health — Corregido GPU que aparecia dos veces cuando se detectaba por dmesg y por error PCI',
                        ],
                        'en' => [
                            'update.sh systemd — Fixed __PANEL_PORT__ placeholder to __PANEL_INTERNAL_PORT__ which caused 502 Bad Gateway',
                            'update.sh auto-relaunch — If update.sh changes during git pull, re-executes with new version automatically',
                            'GPU multi-host — detectGpus() queries database for remote hosts instead of local nvidia-smi',
                            'Update banner — Auto-checks GitHub if no cache exists or cache expired',
                            'Remote network interfaces — Servers with non-eth0 interfaces (e.g. eno1) work without manual config',
                            'Duplicate GPU in Health — Fixed GPU appearing twice when detected from both dmesg and PCI error',
                        ],
                    ],
                ],
            ],
            [
                'version' => '0.7.0',
                'date' => '2026-03-17',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Monitoring — Dashboard completo de monitorizacion con metricas de red, CPU y RAM en tiempo real',
                            'Graficas MRTG-style — Chart.js con RX/TX por interfaz (eth0, wg0), selectores de rango (1h/6h/24h/7d/30d/1y)',
                            'Historico 3 niveles — Datos raw (48h retencion), agregados por hora (90 dias), agregados diarios (ilimitado)',
                            'Health Score — Puntuacion 0-100 basada en CPU, RAM y trafico de red con penalizaciones ponderadas',
                            'Alertas — Alertas automaticas por CPU alta (>90%), RAM alta (>90%), trafico de red (>800Mbps) y GPU (temp >85C, util >95%)',
                            'Notificacion de alertas — Las alertas se envian por Email/Telegram via NotificationService con anti-spam (1 por tipo cada 5 min)',
                            'Acknowledge de alertas — Boton para marcar alertas como leidas, limpieza automatica de alertas acknowledged >30 dias',
                            'GPU Monitoring — Deteccion automatica de GPUs NVIDIA via nvidia-smi: utilizacion, memoria, temperatura y consumo',
                            'GPU Multi-GPU — Soporte para multiples GPUs con graficas independientes por GPU (util, memoria, temp, power)',
                            'Collector cron — Script bin/monitor-collector.php cada 30s con flock, delta calculation y limpieza automatica',
                            'Timezone en graficas — Las graficas muestran la hora de la zona configurada en Settings > Server (no la del navegador)',
                            'System Health — Nueva seccion en Settings con verificacion de crons, extensiones PHP, binarios y permisos de directorios',
                            'System Health Repair — Boton para reparar crons faltantes o vacios desde el panel',
                            'NTP status — Informacion de sincronizacion NTP en Settings > Server',
                            'PostgreSQL en UTC — La instancia del panel (5433) configurada en UTC para almacenamiento limpio de timestamps',
                            'Auto-Update — Sistema de actualizacion desde el panel: detecta nuevas versiones en GitHub, muestra changelog y actualiza con un click',
                            'Update banner — Banner en el header que notifica cuando hay una version nueva disponible',
                            'Settings > Updates — Pagina de actualizaciones con version actual/remota, boton de comprobar y actualizar, progreso en tiempo real',
                            'Update no-interactivo — Flag --auto en update.sh para ejecucion desde el panel sin prompts interactivos',
                        ],
                        'en' => [
                            'Monitoring — Full monitoring dashboard with real-time network, CPU and RAM metrics',
                            'MRTG-style charts — Chart.js with RX/TX per interface (eth0, wg0), range selectors (1h/6h/24h/7d/30d/1y)',
                            '3-tier history — Raw data (48h retention), hourly aggregates (90 days), daily aggregates (unlimited)',
                            'Health Score — 0-100 score based on CPU, RAM and network traffic with weighted penalties',
                            'Alerts — Automatic alerts for high CPU (>90%), high RAM (>90%), network traffic (>800Mbps) and GPU (temp >85C, util >95%)',
                            'Alert notifications — Alerts sent via Email/Telegram through NotificationService with anti-spam (1 per type per 5 min)',
                            'Alert acknowledge — Button to mark alerts as read, automatic cleanup of acknowledged alerts >30 days',
                            'GPU Monitoring — Automatic NVIDIA GPU detection via nvidia-smi: utilization, memory, temperature and power draw',
                            'GPU Multi-GPU — Support for multiple GPUs with independent charts per GPU (util, memory, temp, power)',
                            'Collector cron — bin/monitor-collector.php script every 30s with flock, delta calculation and automatic cleanup',
                            'Chart timezone — Charts display time in the timezone configured in Settings > Server (not browser timezone)',
                            'System Health — New Settings section with verification of crons, PHP extensions, binaries and directory permissions',
                            'System Health Repair — Button to repair missing or empty crons from the panel',
                            'NTP status — NTP synchronization info in Settings > Server',
                            'PostgreSQL on UTC — Panel instance (5433) configured in UTC for clean timestamp storage',
                            'Auto-Update — Panel update system: detects new versions on GitHub, shows changelog and updates with one click',
                            'Update banner — Header banner that notifies when a new version is available',
                            'Settings > Updates — Updates page with current/remote version, check and update buttons, real-time progress',
                            'Non-interactive update — --auto flag in update.sh for panel-triggered execution without interactive prompts',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Orden de bases de datos — La seccion PostgreSQL Panel (5433) ahora aparece primera en la pagina de Databases',
                            'musedock_panel primera — Dentro de PostgreSQL Panel, la BD musedock_panel aparece primera en la lista',
                            'Timezone en graficas — Corregido bug donde las graficas mostraban hora del navegador en vez de la zona del servidor',
                            'PostgreSQL timezone — Cambiado de Europe/Berlin a UTC para evitar ambiguedad en timestamps almacenados',
                            'certbot eliminado de Health — Caddy gestiona SSL internamente, certbot no es necesario',
                            'Monitor cron en instalador — El cron musedock-monitor se instala automaticamente en install.sh y update.sh',
                        ],
                        'en' => [
                            'Database ordering — PostgreSQL Panel (5433) section now appears first on the Databases page',
                            'musedock_panel first — Within PostgreSQL Panel, musedock_panel DB appears first in the list',
                            'Chart timezone — Fixed bug where charts showed browser timezone instead of server timezone',
                            'PostgreSQL timezone — Changed from Europe/Berlin to UTC to avoid timestamp ambiguity',
                            'certbot removed from Health — Caddy manages SSL internally, certbot is not needed',
                            'Monitor cron in installer — The musedock-monitor cron is automatically installed in install.sh and update.sh',
                        ],
                    ],
                ],
            ],
            [
                'version' => '0.6.0',
                'date' => '2026-03-17',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Cluster tabs — La página de Cluster se reorganizó en 6 pestañas: Estado, Nodos, Archivos, Failover, Configuración, Cola',
                            'Sincronización Completa — Botón orquestador en pestaña Estado que ejecuta en secuencia: hostings (API) → archivos (rsync) → bases de datos (dump) → certificados SSL',
                            'Endpoint full-sync — POST /settings/cluster/full-sync lanza proceso en background con progreso en tiempo real via AJAX polling',
                            'DB dump sync (Nivel 1) — Sincronización simple de bases de datos entre master y slave usando pg_dump/mysqldump comprimidos con gzip. Se restauran automáticamente en el slave con DROP + CREATE + IMPORT',
                            'DB dump en sync manual — La sincronización manual de archivos ahora también incluye dump y restauración de bases de datos si está habilitado',
                            'DB dump periódico — El cron filesync-worker incluye dumps de BD cada intervalo si está habilitado. Se omite automáticamente si streaming replication (Nivel 2) está activo',
                            'isStreamingActive() — Método en ReplicationService que detecta si la replicación streaming de PostgreSQL o MySQL está activa',
                            'restore-db-dumps — Acción en la API del cluster para que el slave restaure los dumps recibidos. Crea usuarios de BD si no existen',
                            'Backup pre-replicación — Al convertir un servidor a slave de streaming replication, se crea backup automático de todas las bases de datos en /var/backups/musedock/pre-replication/ con timestamp',
                            'Modal convert-to-slave mejorado — Aviso en rojo explicando que se borrarán TODAS las bases de datos locales, lista las BD afectadas, checkbox de backup automático activado por defecto',
                            'Failover con select de nodos — El campo de IP manual para degradar a slave se reemplazó por un selector desplegable de nodos conectados',
                            'Failover con password — Promover a Master y Degradar a Slave requieren contraseña de administrador con validación AJAX y modales explicativos',
                            'System Users — Sección de solo lectura mostrando todos los usuarios del sistema Linux (UID, grupos, shell, home)',
                            'Hosting repair on re-sync — Si un hosting ya existe en el slave, se repara (UID, shell, grupos, password hash, caddy_route_id) en vez de saltarlo',
                            'SSL cert detection en slave — El panel detecta certificados SSL copiados del master via Caddy admin API y filesystem',
                            'Sync progress modal — Modal con barra de progreso, cronómetro y dominio actual durante la sincronización. Persiste tras recargar página',
                            'Auto-configurar replicación en slave — Botón "Convertir este nodo en Slave de X" con modal de advertencia, backup automático y verificación de contraseña',
                            'Nodo virtual en slave — Si el slave no tiene nodos de cluster registrados pero conoce la IP del master, muestra un nodo virtual para auto-configurar',
                        ],
                        'en' => [
                            'Cluster tabs — Cluster page reorganized into 6 tabs: Status, Nodes, Files, Failover, Config, Queue',
                            'Full Sync — Orchestrator button in Status tab that runs in sequence: hostings (API) → files (rsync) → databases (dump) → SSL certificates',
                            'Full-sync endpoint — POST /settings/cluster/full-sync launches background process with real-time AJAX progress polling',
                            'DB dump sync (Level 1) — Simple database sync between master and slave using pg_dump/mysqldump compressed with gzip. Auto-restored on slave with DROP + CREATE + IMPORT',
                            'DB dump in manual sync — Manual file sync now also includes database dump and restore if enabled',
                            'Periodic DB dump — The filesync-worker cron includes DB dumps each interval if enabled. Automatically skipped if streaming replication (Level 2) is active',
                            'isStreamingActive() — ReplicationService method that detects if PostgreSQL or MySQL streaming replication is active',
                            'restore-db-dumps — Cluster API action for the slave to restore received dumps. Creates DB users if they don\'t exist',
                            'Pre-replication backup — When converting a server to streaming slave, automatically backs up all databases to /var/backups/musedock/pre-replication/ with timestamp',
                            'Improved convert-to-slave modal — Red warning explaining ALL local databases will be deleted, lists affected DBs, auto-backup checkbox enabled by default',
                            'Failover with node selector — Manual IP input for demote-to-slave replaced by dropdown of connected nodes',
                            'Failover with password — Promote to Master and Demote to Slave require admin password with AJAX validation and detailed modals',
                            'System Users — Read-only section showing all Linux system users (UID, groups, shell, home)',
                            'Hosting repair on re-sync — If a hosting already exists on slave, repairs it (UID, shell, groups, password hash, caddy_route_id) instead of skipping',
                            'SSL cert detection on slave — Panel detects SSL certificates copied from master via Caddy admin API and filesystem',
                            'Sync progress modal — Modal with progress bar, timer and current domain during sync. Persists after page reload',
                            'Auto-configure replication on slave — "Convert this node to Slave of X" button with warning modal, auto-backup and password verification',
                            'Virtual node on slave — If slave has no cluster nodes but knows master IP, shows a virtual node for auto-configure',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Tildes en español — Corregidas todas las tildes faltantes en la página de Cluster (más de 50 correcciones)',
                            'Caddy Route N/A en slave — caddy_route_id ahora se incluye en el payload de sincronización de hostings',
                            'JSON sync modal — Corregido mismatch de campos entre backend (synced/failed) y frontend (ok_count/fail_count)',
                            'filesync-run.php bootstrap — Corregido error de archivo no encontrado usando bootstrap inline',
                            'rsync --delete en certs — Los certificados del slave ya no se borran al sincronizar',
                            'DROP DATABASE con conexiones activas — Añadido pg_terminate_backend + DROP DATABASE WITH (FORCE) con fallback para PG < 13',
                            'Session key en verify-admin-password — Corregido $_SESSION[admin_id] inexistente por $_SESSION[panel_user][id]',
                            'Auto-configure en slave sin nodos — El botón de auto-configurar ahora aparece en el slave usando nodo virtual del master',
                        ],
                        'en' => [
                            'Spanish tildes — Fixed all missing accents across the Cluster page (50+ corrections)',
                            'Caddy Route N/A on slave — caddy_route_id now included in hosting sync payload',
                            'JSON sync modal — Fixed field mismatch between backend (synced/failed) and frontend (ok_count/fail_count)',
                            'filesync-run.php bootstrap — Fixed file not found error using inline bootstrap',
                            'rsync --delete on certs — Slave certificates no longer deleted during sync',
                            'DROP DATABASE with active connections — Added pg_terminate_backend + DROP DATABASE WITH (FORCE) with PG < 13 fallback',
                            'Session key in verify-admin-password — Fixed non-existent $_SESSION[admin_id] to $_SESSION[panel_user][id]',
                            'Auto-configure on slave without nodes — Auto-configure button now appears on slave using virtual master node',
                        ],
                    ],
                ],
            ],
            [
                'version' => '0.5.3',
                'date' => '2026-03-16',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            'File Sync — Sincronización de archivos entre master y slaves via SSH (rsync) o HTTPS (API), con cron worker automático',
                            'File Sync SSL certs — Sincronización de certificados SSL de Caddy entre nodos con propiedad correcta (caddy:caddy)',
                            'File Sync ownership — rsync con --chown y HTTPS con owner_user para corregir UIDs entre servidores',
                            'File Sync UI — Botones funcionales en Cluster: generar clave SSH, instalar en nodo, test SSH, sincronizar ahora, verificar DB host',
                            'SSH info banner — Nota explicativa en la página de Cluster con el flujo de 3 pasos para configurar claves SSH',
                            'Firewall protocolos — Los protocolos ahora se muestran como texto (TCP, UDP, ICMP, ALL) en vez de números',
                            'Firewall descripción — Nueva columna "Descripción" en iptables mostrando estado (RELATED,ESTABLISHED, etc.)',
                            'Firewall protocolo ALL — Opción "Todos" en el selector de protocolo para reglas sin puerto específico',
                            'Cifrado Telegram — Token de Telegram cifrado con AES-256-CBC en panel_settings',
                            'Cifrado SMTP — Password SMTP cifrado con AES-256-CBC en panel_settings',
                            'Instalador Update — Nuevo modo "Actualizar" (opción 4) que aplica cambios incrementales sin reinstalar',
                            'Instalador filesync cron — El cron musedock-filesync se instala automáticamente con el instalador',
                            'SSL cert auto-fill — La ruta de certificados SSL se auto-rellena si se detecta Caddy',
                        ],
                        'en' => [
                            'File Sync — File synchronization between master and slaves via SSH (rsync) or HTTPS (API), with automatic cron worker',
                            'File Sync SSL certs — Caddy SSL certificate sync between nodes with correct ownership (caddy:caddy)',
                            'File Sync ownership — rsync with --chown and HTTPS with owner_user to fix UIDs between servers',
                            'File Sync UI — Working buttons in Cluster: generate SSH key, install on node, test SSH, sync now, verify DB host',
                            'SSH info banner — Explanatory note in Cluster page with 3-step flow for configuring SSH keys',
                            'Firewall protocols — Protocols now shown as text (TCP, UDP, ICMP, ALL) instead of numbers',
                            'Firewall description — New "Description" column in iptables showing state (RELATED,ESTABLISHED, etc.)',
                            'Firewall protocol ALL — "All" option in protocol selector for rules without specific port',
                            'Telegram encryption — Telegram token encrypted with AES-256-CBC in panel_settings',
                            'SMTP encryption — SMTP password encrypted with AES-256-CBC in panel_settings',
                            'Installer Update — New "Update" mode (option 4) that applies incremental changes without reinstalling',
                            'Installer filesync cron — The musedock-filesync cron is automatically installed with the installer',
                            'SSL cert auto-fill — SSL certificate path auto-fills if Caddy is detected',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'SMTP cifrado — Corregido tipo de cifrado (SSL→TLS/STARTTLS) y typo en dirección From',
                            'Firewall IPs — Las reglas muestran IPs numéricas en vez de hostnames (flag -n)',
                            'File Sync permisos — Los archivos sincronizados mantienen el propietario correcto en el slave',
                            'JS funciones faltantes — Añadidas 7 funciones JavaScript que faltaban en la UI de File Sync/Cluster',
                            'JS IDs inconsistentes — Corregidos IDs de HTML que no coincidían con los selectores de JavaScript',
                        ],
                        'en' => [
                            'SMTP encryption — Fixed encryption type (SSL→TLS/STARTTLS) and typo in From address',
                            'Firewall IPs — Rules show numeric IPs instead of hostnames (-n flag)',
                            'File Sync permissions — Synced files maintain correct owner on slave',
                            'Missing JS functions — Added 7 missing JavaScript functions in File Sync/Cluster UI',
                            'Inconsistent JS IDs — Fixed HTML IDs that didn\'t match JavaScript selectors',
                        ],
                    ],
                ],
            ],
            [
                'version' => '0.5.2',
                'date' => '2026-03-16',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Notificaciones — Nueva pestaña Settings > Notificaciones con Email (SMTP/PHP mail) y Telegram unificados',
                            'Email SMTP avanzado — Selector de cifrado STARTTLS/SSL/Ninguno, test de envio inline con AJAX',
                            'Email destinatario inteligente — Por defecto usa el email del perfil del admin, con override manual opcional',
                            'Firewall editable — Las reglas del firewall ahora se pueden editar (antes solo eliminar), modal de edicion con todos los campos',
                            'Firewall interfaces de red — Muestra todas las interfaces del servidor con IP real (ya no 127.0.0.1)',
                            'Firewall direccion — Columna IN/OUT visible en el listado de reglas',
                            'Databases multi-instancia — Vista de BBDD muestra PostgreSQL Hosting (5432, replicable), PostgreSQL Panel (5433) y MySQL agrupados',
                            'Databases reales — Lista todas las bases de datos reales del sistema, no solo las gestionadas por el panel',
                            'Activity Log filtros — Busqueda por texto, filtro por accion y por admin, paginacion de 50 registros',
                            'Activity Log limpieza — Boton para limpiar logs antiguos (7/30/90/180 dias) y vaciar todo con verificacion de password',
                            'Visor de logs limpieza — Boton para vaciar archivos de log individuales con confirmacion SweetAlert',
                            'Caddy access logs — Los logs de acceso de Caddy por dominio ahora aparecen en el visor de logs',
                        ],
                        'en' => [
                            'Notifications — New Settings > Notifications tab with unified Email (SMTP/PHP mail) and Telegram',
                            'Advanced SMTP email — STARTTLS/SSL/None encryption selector, inline send test with AJAX',
                            'Smart recipient email — Defaults to admin profile email, with optional manual override',
                            'Editable firewall — Firewall rules can now be edited (previously delete-only), edit modal with all fields',
                            'Firewall network interfaces — Shows all server interfaces with real IP (no longer 127.0.0.1)',
                            'Firewall direction — IN/OUT column visible in rule listing',
                            'Multi-instance databases — DB view shows PostgreSQL Hosting (5432, replicable), PostgreSQL Panel (5433) and MySQL grouped',
                            'Real databases — Lists all real system databases, not just panel-managed ones',
                            'Activity Log filters — Text search, action filter, admin filter, 50-record pagination',
                            'Activity Log cleanup — Button to clean old logs (7/30/90/180 days) and clear all with password verification',
                            'Log viewer cleanup — Button to truncate individual log files with SweetAlert confirmation',
                            'Caddy access logs — Per-domain Caddy access logs now appear in the log viewer',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Firewall reglas DENY — Las reglas DENY/REJECT ahora aparecen correctamente en el listado (regex corregido)',
                            'Firewall borde blanco — Eliminado borde blanco de la tabla de interfaces de red',
                            'Email remitente — El From por defecto ahora usa el email del admin (antes usaba panel@hostname)',
                            'Email destinatario — Corregido "No hay email configurado" que ocurria porque la query filtraba por role=admin en vez de superadmin',
                            'PHP mail() error claro — Muestra mensaje especifico cuando sendmail/postfix no esta instalado',
                            'Session key password — Corregido $_SESSION[admin_id] inexistente por $_SESSION[panel_user][id] en verificacion de password (Vaciar todo logs y Eliminar BD)',
                            'Icono busqueda invisible — Añadido color blanco al icono de lupa en Activity Log (era oscuro sobre fondo oscuro)',
                            'Notificaciones migradas — Las config de SMTP/Telegram se movieron de Cluster a la nueva pestaña Notificaciones con migracion automatica de claves',
                        ],
                        'en' => [
                            'Firewall DENY rules — DENY/REJECT rules now appear correctly in the listing (regex fixed)',
                            'Firewall white border — Removed white border from network interfaces table',
                            'Sender email — Default From now uses admin email (was using panel@hostname)',
                            'Recipient email — Fixed "No email configured" caused by query filtering role=admin instead of superadmin',
                            'PHP mail() clear error — Shows specific message when sendmail/postfix is not installed',
                            'Session key password — Fixed non-existent $_SESSION[admin_id] to $_SESSION[panel_user][id] in password verification (Clear all logs and Delete DB)',
                            'Invisible search icon — Added white color to search icon in Activity Log (was dark on dark background)',
                            'Notifications migrated — SMTP/Telegram config moved from Cluster to new Notifications tab with automatic key migration',
                        ],
                    ],
                ],
            ],
            [
                'version' => '0.5.1',
                'date' => '2026-03-17',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Replicacion 3 modos — Master manual (solo config, sin credenciales), Slave manual, Auto-cluster',
                            'Usuarios de replicacion — CRUD con password autogenerado y boton copiar, se muestra una sola vez',
                            'IPs autorizadas — Gestion de pg_hba.conf y MySQL GRANT desde el panel, añadir/eliminar IPs de slaves',
                            'Auto-configuracion cluster — El slave pide credenciales al master via API, pg_basebackup automatico',
                            'Dashboard procesos — Click en card CPU/RAM abre modal con top procesos en tiempo real (auto-refresh 3s)',
                            'Dashboard monitor — Tabla de procesos con PID, usuario, CPU%, RAM%, RSS, estado, comando, barras de color',
                        ],
                        'en' => [
                            'Replication 3 modes — Manual master (config only, no credentials), manual slave, auto-cluster',
                            'Replication users — CRUD with auto-generated password and copy button, shown once only',
                            'Authorized IPs — pg_hba.conf and MySQL GRANT management from the panel, add/remove slave IPs',
                            'Cluster auto-configure — Slave requests credentials from master via API, automatic pg_basebackup',
                            'Dashboard processes — Click CPU/RAM card opens real-time top processes modal (auto-refresh 3s)',
                            'Dashboard monitor — Process table with PID, user, CPU%, RAM%, RSS, state, command, color bars',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Replicacion UX — Eliminado formulario confuso de credenciales al activar master',
                            'Rutas replicacion — Corregidas todas las rutas de formularios (404 en version anterior)',
                            'Vista replicacion — Corregido View::csrfField() inexistente por View::csrf()',
                        ],
                        'en' => [
                            'Replication UX — Removed confusing credentials form when activating master',
                            'Replication routes — Fixed all form routes (404 in previous version)',
                            'Replication view — Fixed non-existent View::csrfField() to View::csrf()',
                        ],
                    ],
                ],
            ],
            [
                'version' => '0.5.0',
                'date' => '2026-03-16',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Cluster multi-servidor — Arquitectura master/slave entre paneles con API bidireccional y token Bearer',
                            'API de Cluster — Endpoints /api/cluster/status, heartbeat y action para comunicacion entre nodos',
                            'Sincronizacion de hostings — Cola cluster_queue para propagar creacion/eliminacion/suspension entre nodos',
                            'Heartbeat y monitoreo — Deteccion automatica de nodos caidos, alertas por email SMTP y Telegram',
                            'Failover — Promover slave a master y degradar master a slave desde el panel',
                            'Worker cron — bin/cluster-worker.php para procesar cola, heartbeats y alertas automaticas',
                            'Instalador dual PostgreSQL — Cluster dedicado en puerto 5433, migracion automatica desde 5432',
                            'Roles de replicacion por motor — repl_pg_role y repl_mysql_role independientes',
                        ],
                        'en' => [
                            'Multi-server cluster — Master/slave architecture between panels with bidirectional API and Bearer token',
                            'Cluster API — /api/cluster/status, heartbeat and action endpoints for inter-node communication',
                            'Hosting sync — cluster_queue for propagating account creation/deletion/suspension across nodes',
                            'Heartbeat and monitoring — Automatic detection of unreachable nodes, email SMTP and Telegram alerts',
                            'Failover — Promote slave to master and demote master to slave from the panel',
                            'Cron worker — bin/cluster-worker.php for queue processing, heartbeats and automatic alerts',
                            'Dual PostgreSQL installer — Dedicated cluster on port 5433, automatic migration from 5432',
                            'Per-engine replication roles — Independent repl_pg_role and repl_mysql_role',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Instalador Caddy HTTPS — tls internal on_demand, resuelto conflicto con nginx en puerto 80',
                            'Instalador verify mode — set +e para que los checks no maten el script, 10 secciones diagnostico',
                            'Instalador crons — Cron cluster-worker cada minuto, pg_dump backup cada hora con retencion 48h',
                        ],
                        'en' => [
                            'Installer Caddy HTTPS — tls internal on_demand, resolved nginx port 80 conflict',
                            'Installer verify mode — set +e so checks don\'t kill the script, 10 diagnostic sections',
                            'Installer crons — Cluster-worker cron every minute, hourly pg_dump backup with 48h retention',
                        ],
                    ],
                ],
            ],
            [
                'version' => '0.4.0',
                'date' => '2026-03-15',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Replicacion avanzada — Multiples slaves por master, IPs dual (primaria + fallback WireGuard)',
                            'Replicacion sincrona/asincrona — Modo configurable por slave en PostgreSQL',
                            'Replicacion logica PostgreSQL — Seleccionar bases de datos a replicar en vez de todo el cluster',
                            'GTID MySQL — Soporte GTID-based replication, mostrar GTID position en monitor',
                            'Monitor multi-slave — Estado individual por slave con lag, bytes pendientes, conexion activa',
                            'WireGuard VPN — Instalar, configurar wg0, CRUD de peers, generar claves y config remota, ping/latencia',
                            'Firewall — Auto-deteccion UFW/iptables, ver/añadir/eliminar reglas, boton de emergencia, sugerencias',
                        ],
                        'en' => [
                            'Advanced replication — Multiple slaves per master, dual IPs (primary + WireGuard fallback)',
                            'Sync/async replication — Configurable mode per slave in PostgreSQL',
                            'PostgreSQL logical replication — Select specific databases to replicate instead of full cluster',
                            'MySQL GTID — GTID-based replication support, show GTID position in monitor',
                            'Multi-slave monitor — Individual slave status with lag, pending bytes, active connection',
                            'WireGuard VPN — Install, configure wg0, peer CRUD, generate keys and remote config, ping/latency',
                            'Firewall — Auto-detect UFW/iptables, view/add/delete rules, emergency button, suggestions',
                        ],
                    ],
                ],
            ],
            [
                'version' => '0.3.0',
                'date' => '2026-03-15',
                'badge' => 'success',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Backups — Backup/restore por cuenta (archivos + BD MySQL/PostgreSQL), descarga, eliminacion con confirmacion',
                            'Fail2Ban — Ver jails activos, IPs baneadas, desbloquear IPs desde el panel',
                            'Visor de logs — Logs de Caddy, FPM, cuentas y sistema con navegacion por archivo',
                            'Base de datos PostgreSQL — Crear/eliminar BD PostgreSQL por cuenta desde el panel',
                            'Base de datos protegida — La BD del sistema (musedock_panel) se muestra como protegida y no se puede borrar',
                            'Confirmacion con password — Borrar BD y backups requiere password del admin',
                            'Changelog — Pagina de versiones con toggle ES/EN, version clickeable en sidebar',
                        ],
                        'en' => [
                            'Backups — Per-account backup/restore (files + MySQL/PostgreSQL DB), download, deletion with confirmation',
                            'Fail2Ban — View active jails, banned IPs, unblock IPs from the panel',
                            'Log browser — Caddy, FPM, account and system logs with file navigation',
                            'PostgreSQL databases — Create/delete PostgreSQL databases per account from the panel',
                            'Protected database — System DB (musedock_panel) shown as protected and cannot be deleted',
                            'Password confirmation — Deleting databases and backups requires admin password',
                            'Changelog — Version history page with ES/EN toggle, clickable version in sidebar',
                        ],
                    ],
                ],
            ],
            [
                'version' => '0.2.0',
                'date' => '2026-03-15',
                'badge' => 'info',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Settings > Servidor — Info del servidor, zona horaria configurable, dominio del panel, selector HTTP/HTTPS',
                            'Settings > PHP — Configuracion global de php.ini por version, lista de extensiones, reinicio FPM',
                            'Settings > SSL/TLS — Certificados activos de Caddy, politicas TLS, info Let\'s Encrypt',
                            'Settings > Seguridad — IPs permitidas en vivo, sesiones activas, info de cookies',
                            'PHP por cuenta — memory_limit, upload_max, post_max, max_execution_time por hosting account',
                            'Gestion de bases de datos MySQL — Crear/eliminar BD MySQL por cuenta, usuarios con prefijo',
                            'Tabla panel_settings — Almacen clave-valor para configuracion del panel',
                            'Tabla servers — Preparacion para clustering (localhost por defecto)',
                            'Campo server_id en hosting_accounts — Preparacion para multi-servidor',
                            'Instalador HTTPS — Caddy como reverse proxy con certificado autofirmado',
                            'Instalador i18n — Seleccion de idioma ES/EN, todos los textos traducidos',
                            'Instalador firewall — Deteccion UFW/iptables, estado del puerto',
                            'Modo verificacion — Health check sin tocar nada',
                            'Desinstalador — bin/uninstall.sh con confirmaciones paso a paso',
                        ],
                        'en' => [
                            'Settings > Server — Server info, configurable timezone, panel domain, HTTP/HTTPS selector',
                            'Settings > PHP — Global php.ini config per version, extension list, FPM restart',
                            'Settings > SSL/TLS — Active Caddy certificates, TLS policies, Let\'s Encrypt info',
                            'Settings > Security — Live allowed IPs, active sessions, cookie info',
                            'Per-account PHP — memory_limit, upload_max, post_max, max_execution_time per hosting account',
                            'MySQL database management — Create/delete MySQL databases per account, prefixed users',
                            'panel_settings table — Key-value store for panel configuration',
                            'servers table — Clustering preparation (localhost default)',
                            'server_id field in hosting_accounts — Multi-server preparation',
                            'Installer HTTPS — Caddy as reverse proxy with self-signed certificate',
                            'Installer i18n — ES/EN language selection, all texts translated',
                            'Installer firewall — UFW/iptables detection, port status',
                            'Verify mode — Health check without changing anything',
                            'Uninstaller — bin/uninstall.sh with step-by-step confirmations',
                        ],
                    ],
                    'fixed' => [
                        'es' => [
                            'Login HTTP — Cookie Secure solo en HTTPS (antes bloqueaba login en HTTP)',
                            'HSTS condicional — Header solo en conexiones HTTPS',
                            'Favicon — Eliminado punto verde, solo muestra la M',
                            'Health check — Fallback multi-URL (HTTPS, HTTP interno, HTTP directo)',
                            'Firewall iptables — Deteccion correcta de policy DROP y reglas ACCEPT all',
                        ],
                        'en' => [
                            'HTTP login — Secure cookie flag only on HTTPS (was blocking login on HTTP)',
                            'Conditional HSTS — Header only on HTTPS connections',
                            'Favicon — Removed green dot, shows only the M',
                            'Health check — Multi-URL fallback (HTTPS, internal HTTP, direct HTTP)',
                            'Firewall iptables — Correct policy DROP detection and ACCEPT all rules',
                        ],
                    ],
                ],
            ],
            [
                'version' => '0.1.0',
                'date' => '2026-03-14',
                'badge' => 'secondary',
                'changes' => [
                    'added' => [
                        'es' => [
                            'Dashboard — CPU, RAM, disco, cuentas de hosting, info del sistema',
                            'Hosting Accounts — Crear, suspender, activar, eliminar cuentas con usuario Linux, pool FPM y ruta Caddy',
                            'Dominios — Gestion de dominios por cuenta, verificacion DNS, alias',
                            'Clientes — Vincular cuentas de hosting a clientes',
                            'Settings > Servicios — Iniciar/detener/reiniciar Caddy, MySQL, PostgreSQL, PHP-FPM',
                            'Settings > Cron — Crear, editar, eliminar tareas cron por usuario',
                            'Settings > Caddy — Visor de rutas API, politicas TLS, config raw JSON',
                            'Activity Log — Historial completo de acciones del admin',
                            'Perfil — Cambiar usuario, email, contraseña',
                            'Setup wizard — Asistente de primera configuracion',
                            'Tema oscuro — Interfaz moderna con Bootstrap 5',
                            'Seguridad — CSRF, sesiones seguras, prevencion de inyeccion, headers de seguridad',
                            'Instalador automatizado — Deteccion de OS, instalacion de dependencias',
                            'Servicio systemd — Restart automatico',
                        ],
                        'en' => [
                            'Dashboard — CPU, RAM, disk, hosting accounts, system info',
                            'Hosting Accounts — Create, suspend, activate, delete accounts with Linux user, FPM pool, and Caddy route',
                            'Domains — Domain management per account, DNS verification, aliases',
                            'Customers — Link hosting accounts to customers',
                            'Settings > Services — Start/stop/restart Caddy, MySQL, PostgreSQL, PHP-FPM',
                            'Settings > Cron — Create, edit, delete cron jobs per user',
                            'Settings > Caddy — API routes viewer, TLS policies, raw JSON config',
                            'Activity Log — Full admin action history',
                            'Profile — Change username, email, password',
                            'Setup wizard — First-time configuration assistant',
                            'Dark theme — Modern interface with Bootstrap 5',
                            'Security — CSRF, secure sessions, injection prevention, security headers',
                            'Automated installer — OS detection, dependency installation',
                            'Systemd service — Automatic restart',
                        ],
                    ],
                ],
            ],
        ];
    }
}
