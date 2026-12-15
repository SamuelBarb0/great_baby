<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Quien efectivamente vacía la cola.
 *
 * Todo lo de abajo encola trabajo, y hasta hoy no había nadie corriendo un
 * `queue:work`: los documentos se encolaban y se quedaban ahí. Peor, los jobs
 * de SIIGO caducan a las 12 horas (`retryUntil`), así que pasado ese plazo el
 * worker los descarta SIN llamar a la API y el documento no llega nunca. El
 * 2026-11-03 había 112 trabajos de una semana atrás, todos muertos, y la
 * cobertura en SIIGO era 0 % de 28 facturas sin que nada lo avisara.
 *
 * Con esto basta el cron de un minuto que ya pide Laravel (`schedule:run`):
 * cada minuto se levanta un worker, vacía lo que haya y se va. `--max-time`
 * lo corta antes del minuto siguiente y el candado de 2 min evita que se
 * apilen si una corrida se cuelga.
 */
Schedule::command('queue:work --queue=siigo,default --stop-when-empty --max-time=55 --tries=3')
    ->everyMinute()
    ->withoutOverlapping(2)
    ->runInBackground();

/*
 * Las guías y el reporte del corte (cola `guias`) NO se lanzan desde acá: van
 * en su propia tarea de cron en hPanel (30-nov-2026), cada minuto:
 *
 *   php …/great_baby/artisan queue:work --queue=guias --stop-when-empty --max-time=290 --tries=1
 *
 * Hostinger lanza cada tarea con `flock -w 1`, y lo que schedule:run deja en
 * segundo plano hereda ese candado: un worker de guías lanzado desde acá que
 * pasara del minuto hacía que el cron se saltara el minuto entero (las guías
 * salían un minuto sí y otro no, y con un worker de 5 minutos se paraba todo
 * el scheduler). En su tarea propia tiene su propio candado: vive hasta 5
 * minutos sin bloquear a nadie, y su flock evita que corran dos.
 *
 * Al desplegar: `php artisan queue:restart`, o el worker de guías sigue con el
 * código viejo hasta que termine.
 */

// §6 diseño Dropi — libera locks vencidos del alistador cada 2 min.
Schedule::command('dropi:liberar-locks')->everyTwoMinutes()->withoutOverlapping();

// F15 · re-matcheo periódico de wallet huérfanos (movimientos que llegaron antes
// de que el pedido apareciera en el sync).
Schedule::command('dropi:reconciliar-huerfanos')->everyThirtyMinutes()->withoutOverlapping();
// Tarjeta 8 · avisos de la campana (plazo 48/72 h, paquetes por fuera,
//   devoluciones, diferencias). Una vez por pedido y nivel.
Schedule::command('dropi:alertas')->everyThirtyMinutes()->withoutOverlapping();

// §7 TO-BE Cartera — barrido diario de cobranza WhatsApp a las 9:00.
Schedule::command('cartera:cobrar')->dailyAt('09:00')->withoutOverlapping();

/*
 * Lunes a primera hora: qué bodegas llevan demasiado sin contarse.
 *
 * Semanal y no diario a propósito. Un aviso que sale todos los días se vuelve
 * paisaje, y contar una bodega no es algo que se resuelva el mismo día.
 */
Schedule::command('inventario:recordar-conteo')->weeklyOn(1, '07:00')->withoutOverlapping();

/*
 * El conteo del día: unas pocas posiciones, sin cerrar la bodega.
 *
 * El aviso de arriba dice qué bodega lleva mucho sin contarse; esto es lo que
 * hace que no vuelva a pasar. Una toma física de la bodega entera son 436
 * posiciones y nadie la termina, así que en la práctica no se contaba nunca.
 * De a diez al día, la bodega se recorre completa en unos dos meses.
 *
 * A las 6:30, antes de que empiece el movimiento: una posición contada con
 * despachos encima no dice nada.
 *
 * NACE APAGADO. El comando sale sin hacer nada mientras la regla
 * `inventario.conteo_ciclico_activo` esté en cero, que es como viene. Se
 * enciende desde Reglas el día que el área decida arrancar: antes de eso
 * aparecerían tomas que nadie va a contar, y cada una bloquea su estante.
 */
Schedule::command('inventario:conteo-del-dia')
    ->dailyAt('06:30')->timezone('America/Bogota')->withoutOverlapping();

/*
 * Gestión Humana · recordatorio de períodos de prueba. Lunes temprano.
 *
 * Semanal y no diario: el plazo se mide en MESES, y con los días de
 * anticipación que pone la regla alcanza para avisar dos o tres veces antes de
 * que venza. Un aviso que sale todos los días se vuelve paisaje, y entonces
 * deja de avisar.
 *
 * Había dos comandos agendados para esto —`rrhh:avisar-prueba` a diario y
 * `rrhh:avisar-periodos-prueba` los lunes—, con tipos de aviso distintos y
 * destinatarios invertidos. Queda uno.
 */
Schedule::command('rrhh:avisar-prueba')
    ->weeklyOn(1, '07:30')->timezone('America/Bogota')->withoutOverlapping();

// Después de la cobranza del día: lo que cruzó los 120 sube a Gerencia.
Schedule::command('cartera:escalar-vencidas')->dailyAt('09:30')->withoutOverlapping();

// SIIGO — sync incremental de productos (B3-M6 · escalonado al minuto :02 de
// cada cuarto de hora para no colisionar con inventario/empaque; usa cursor
// updated_start ISO-8601 desde el último sync exitoso).
Schedule::command('siigo:sync-productos')
    ->cron('2-59/15 * * * *')
    ->withoutOverlapping();
Schedule::command('siigo:sync clientes')->everyThreeHours()->withoutOverlapping();
Schedule::command('siigo:sync catalogos')->dailyAt('03:00')->withoutOverlapping();
// B3-M5 · purga nocturna del log SIIGO (retención 30 días por default).
Schedule::command('siigo:purgar-logs')->dailyAt('02:30')->withoutOverlapping();
// TEST-S7 · comparador diario ERP ↔ SIIGO (03:45 Bogotá). Genera reporte en
// storage/app/siigo-diario/ y manda WhatsApp si hay discrepancias del día.
Schedule::command('siigo:comparador-diario')
    ->dailyAt('03:45')->timezone('America/Bogota')->withoutOverlapping();

// Red de seguridad: reencola todo documento que debería estar en SIIGO y no
// está. Los observers ya empujan al crear cada documento, pero eso se pierde si
// en ese momento la cola estaba caída, SIIGO no respondía o faltaba mapear una
// cuenta — y nadie vuelve a intentarlo. Corre después del comparador para que
// el reporte del día ya refleje lo reenviado.
Schedule::command('siigo:empujar-pendientes')
    ->dailyAt('04:15')->timezone('America/Bogota')->withoutOverlapping();

// M3 Inventario — barrido cada 15 min · escalonado al minuto :07.
Schedule::command('inventario:barrer')
    ->cron('7-59/15 * * * *')
    ->withoutOverlapping();

// Empaque — cierra registros en_curso abandonados (> 30 min sin actividad)
// · escalonado al minuto :12.
Schedule::command('empaque:cerrar-huerfanos')
    ->cron('12-59/15 * * * *')
    ->withoutOverlapping();

// Backup nocturno: BD (mysqldump) + fotos empaque (tar.gz), retención 14 días.
Schedule::command('gb:backup --keep=14')->dailyAt('02:00')->withoutOverlapping();

// MEJORAS-A · Reporte semanal WhatsApp a Aracely los lunes 8am (Bogotá).
Schedule::command('reporte:semanal')->weeklyOn(1, '08:00')->timezone('America/Bogota')->withoutOverlapping();

// M1 · Segmentación de clientes — semanal domingos 04:00
Schedule::command('crm:segmentar-clientes')->weeklyOn(0, '04:00')->withoutOverlapping();

// Retención fotos empaque (Habeas Data) — diario 03:30
Schedule::command('gb:purgar-fotos-empaque')->dailyAt('03:30')->withoutOverlapping();

// Cuando llegue la API de Dropi (§26) → activar sync automático:
// Schedule::command('dropi:sync --horas=1')->everyFiveMinutes()->withoutOverlapping();

// Driver web de Dropi · sync casi en tiempo real en tres ritmos (SincronizarDropiWeb).
//   Solo corre con DROPI_WEB_SYNC=true y una sesión conectada en Dropi → Conexión Dropi.
$dropiWebSync = fn () => (bool) config('dropi.web.sync_activo');
Schedule::command('dropi:web-sync recientes')->everyFifteenSeconds()->withoutOverlapping(2)->when($dropiWebSync);
Schedule::command('dropi:web-sync ventana')->everyMinute()->withoutOverlapping(10)->when($dropiWebSync)->skip(fn () => now()->minute % 5 === 0);
// Lo que está por empacar, creado cuando sea (15-dic-2026: 25 órdenes confirmadas
//   tarde no entraron). En su minuto no corre «ventana», para no alargar el cron.
Schedule::command('dropi:web-sync pendientes')->everyFiveMinutes()->withoutOverlapping(10)->when($dropiWebSync);
Schedule::command('dropi:web-sync transito')->everyTenMinutes()->withoutOverlapping(30)->when($dropiWebSync);
// Lo que el ERP tiene sin despachar, pedido por pedido contra Dropi: los que el
//   dropshipper edita (Dropi los reemplaza) no vuelven a salir en la lista y se
//   quedaban pendientes en el alistador y los cortes (26-nov-2026). 40 por vuelta
//   cada 10 min: todo lo pendiente se revisa en menos de una hora.
Schedule::command('dropi:revisar-pendientes --max=40')->everyTenMinutes()->withoutOverlapping(15)->runInBackground()->when($dropiWebSync);
// Pagos: Dropi paga ~1 día después de la entrega sin cambiar el estatus; se
//   revisa el detalle de los entregados sin pago (trae su `history_wallet`).
Schedule::command('dropi:web-sync pagos --max-detalles=60')->everyThirtyMinutes()->withoutOverlapping(20)->when($dropiWebSync);
// Wallet: los pagos de Dropi entran por lotes durante el día; cada 30 min basta.
Schedule::command('dropi:web-wallet-sync')->everyThirtyMinutes()->withoutOverlapping(20)->when($dropiWebSync);
// Catálogo: «Mis productos en Dropi» muestra la foto que deja «Leer de Dropi».
//   Sólo se refrescaba con ese clic (5-dic-2026: un color nuevo del procesador
//   no salía hasta que alguien leía). Cada 10 minutos, porque bodega sube
//   compras y revisa inventario contra lo que muestra (Samuel): la lectura tarda
//   1-2 min (8 páginas de 40 con 6 s de pausa que pide Dropi). Es el mismo job
//   del botón, único, así que un clic y el horario no leen dos veces a la vez.
//   Sólo lee; no vincula ni crea.
Schedule::job(new \App\Modules\Dropi\Jobs\LeerCatalogoDropiJob)->everyTenMinutes()->when($dropiWebSync);
// Productos que bodega crea directo en Dropi y llegan en pedidos sin existir en
//   el ERP: se crean y vinculan solos (CrearProductosNuevosDropi, 23-nov-2026).
Schedule::command('dropi:crear-productos-nuevos')->everyFiveMinutes()->withoutOverlapping(10)->when($dropiWebSync);
// Manifiestos de entrega a las transportadoras con su PDF y Excel (24-nov-2026).
Schedule::command('dropi:manifiestos')->everyFifteenMinutes()->withoutOverlapping(14)->when($dropiWebSync);

/*
 * Compras · lo que se atrasa en el camino. Son de main (7-nov).
 */
Schedule::command('compras:avisar-contenedores-atrasados')
    ->dailyAt('07:00')->timezone('America/Bogota')->withoutOverlapping();

Schedule::command('compras:avisar-pagos-exterior')
    ->dailyAt('07:05')->timezone('America/Bogota')->withoutOverlapping();

// Tareas del equipo que vencen mañana, hoy o ya se vencieron (3-dic-2026).
Schedule::command('tareas:avisar-vencimientos')
    ->dailyAt('07:10')->timezone('America/Bogota')->withoutOverlapping();

/*
 * Acá iba `rrhh:avisar-periodos-prueba`, y se quitó.
 *
 * Había DOS comandos agendados avisando del mismo período de prueba, con
 * tipos de aviso distintos y destinatarios invertidos: uno le avisaba al jefe
 * cuando YA había opinado y a todo el ERP cuando no —con lo cual Gestión
 * Humana no se enteraba nunca—. Queda uno solo, `rrhh:avisar-prueba`,
 * agendado más abajo los lunes a las 7:30, con los destinatarios correctos.
 *
 * Su clase ya no existe: dejarlo agendado haría fallar el programador entero.
 */
