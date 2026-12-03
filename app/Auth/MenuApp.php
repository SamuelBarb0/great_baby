<?php

namespace App\Auth;

use App\Models\User;

/**
 * Qué puede abrir cada persona en el menú de `/app`.
 *
 * El sidebar de `AppLayout.vue` decidía con listas de nombres de rol escritas
 * en el propio Vue (`roles: [...ROL_SUPER, 'Contador']`). Eso traía dos
 * problemas, los dos verificados en pantalla:
 *
 *   · **Enlaces muertos.** El menú mostraba cosas que el controller no deja
 *     abrir. La Contadora veía «CRM · Segmentación» y recibía 403; el rol
 *     Marketing veía «Parrilla de contenido» y también 403.
 *   · **La pantalla de Roles no mandaba.** Marcarle una casilla a un rol nuevo
 *     no le mostraba nada, porque el menú preguntaba por el NOMBRE del rol.
 *
 * Acá cada clave del menú se resuelve con **la misma expresión que usa el
 * controller de esa ruta**. Si alguna vez se cambia un gate, se cambia también
 * acá y no hay forma de que el menú y la pantalla digan cosas distintas: es un
 * solo lugar, y la prueba `MenuCoincideConAccesoTest` compara ítem por ítem
 * contra el HTTP real de los 11 roles.
 */
final class MenuApp
{
    /**
     * Clave de menú → cómo se autoriza.
     *
     * El comentario de cada línea dice de qué controller salió la expresión,
     * para poder volver a verificarla sin adivinar.
     *
     * @return array<string, bool>
     */
    public static function permisos(?User $u): array
    {
        if (! $u) {
            return [];
        }

        $root = Permisos::esRoot($u);
        $puede = fn (string $s) => Permisos::puede($u, $s);

        return [
            // CosasDelDiaController · esEquipoBodega()
            'cosas_dia' => $puede('bodega'),
            // MapaColombiaController · puede('mapa_colombia')
            'mapa' => $puede('mapa_colombia'),
            // DashboardController · redirige a su inicio si no es root ni Gerente
            'torre_control' => $puede('torre_control'),
            // EstacionEmpaqueController · esAracely() || Alistador|AdminBodega
            // La estacion de empaque ahora exige `vista_alistador` en su puerta:
            //   si el menu la ofreciera por `bodega`, volveriamos a ofrecer lo que
            //   se niega. Es el defecto que este mismo repo ya corrigio cuatro veces.
            'estacion_empaque' => $puede('vista_alistador'),

            // VendedorPedidoController · puede('vendedor')
            'vendedor' => $puede('vendedor'),

            // ColaJorgeController · esAracely()||esAdminBodega()||esAlistador()||Despachador
            'cola_alistamiento' => $root || $puede('bodega') || $puede('vista_alistador') || $puede('logistica'),

            /*
             * SeguimientoGuiasController · puede('logistica')
             *
             * Faltaba, y por eso la pantalla de seguimiento de guías no la veía
             * NADIE: el ítem del menú la pide con la clave `logistica` y acá no
             * se emitía ninguna. Ni siquiera Gerencia, que ve todo lo demás.
             * La pantalla existía, la ruta respondía, y no había cómo llegar.
             *
             * La expresión es la MISMA que la del controlador, que es la razón
             * de ser de este archivo: cuando las dos se separan, o se ofrece un
             * enlace que da 403, o se esconde una pantalla que sí se puede
             * abrir. Esta vez fue lo segundo.
             */
            'logistica' => $puede('logistica'),
            /*
             * PedidosB2BController · la puerta ahora deja entrar también a
             * cartera y a facturación, porque ahí se aprueba y se factura.
             * El menú tiene que decir lo mismo: al abrirles la puerta sin
             * tocar esta línea, el Gerente, el Contador y el Facturador
             * podían entrar a una pantalla que su menú no les ofrecía — la
             * misma desalineación de siempre, sólo que al revés. Lo cazó
             * `MenuCoincideConAccesoTest`.
             */
            'pedidos_b2b' => $puede('bodega') || $u->hasRole('Despachador')
                || $puede('contabilidad') || $puede('facturacion')
                // El vendedor entra acotado a los suyos.
                || $puede('vendedor'),

            // FacturacionController · esAracely() || esFacturador()
            'facturacion' => $puede('facturacion'),

            // Cartera entera (dashboard, facturas, pagos, crédito, notas, etc.) · esContable()
            'cartera' => $puede('contabilidad'),
            // CrmController · esAracely() — no se delega: sólo gerencia.
            'crm' => $puede('crm'),
            // ComisionesController · puede('comisiones') · el cierre mensual
            'comisiones' => $puede('comisiones'),
            // MetodosPagoController · puede('metodos_pago')
            'metodos_pago' => $puede('metodos_pago'),

            // GarantiasController · esAracely() || ServicioCliente|Gerente
            'garantias' => $puede('garantias'),

            // MarketingPrestamosController · rol Marketing
            'marketing' => $puede('marketing'),
            // MarketingController (parrilla) · puede('marketing_parrilla')
            'marketing_parrilla' => $puede('marketing_parrilla'),
            // MarketingController (ficha, tablero) · MarketingCreativo::puedeGestionar
            'marketing_tablero' => $puede('marketing') || $puede('marketing_parrilla'),
            // MarketingLanzamientosController · puede('marketing_lanzamientos')
            'marketing_lanzamientos' => $puede('marketing_lanzamientos'),
            // MarketingInformesController · puede('marketing_informe')
            'marketing_informe' => $puede('marketing_informe'),
            // TareasController · GestionTareas::puedeEntrar()
            'tareas' => $puede('tareas') || $puede('tareas_equipo'),
            // SolicitudesController · puede('solicitudes')
            'solicitudes' => $puede('solicitudes'),
            // MarketingCreativosController@index · gestiona o ve el material compartido
            'marketing_material' => $puede('marketing') || $puede('marketing_parrilla') || $puede('marketing_material'),

            // RrhhController · puede('rrhh')
            'rrhh' => $puede('rrhh'),
            // RequisicionesController · el líder de área entra ACÁ y a nada
            //   más de Gestión Humana: pide personal y sigue lo suyo.
            'rrhh_requisiciones' => $puede('rrhh_requisiciones'),
            // SeleccionController / ContratacionController · el proceso de
            //   selección y la contratación son de Gestión Humana.
            'rrhh_seleccion' => $puede('rrhh_seleccion'),
            // OrdenContratacionController · lo autoriza la Junta Directiva.
            'rrhh_orden_contratacion' => $puede('rrhh_orden_contratacion'),
            // La PANTALLA de órdenes la abren los dos lados, igual que su
            //   middleware: Gestión Humana pide, la Junta decide.
            'rrhh_ordenes' => $puede('rrhh') || $puede('rrhh_orden_contratacion'),
            // NovedadesController · el cuadro que se manda al contador.
            'rrhh_novedades' => $puede('rrhh_novedades'),
            // La nómina: Gestión Humana, gerencia y tesorería, cada una
            //   por lo suyo. Es la pantalla donde está el sueldo de todos.
            'rrhh_nomina' => $puede('rrhh_nomina'),
            // La bandeja de tesorería la ve quien paga, no quien liquida.
            'rrhh_tesoreria' => $puede('contabilidad'),
            // IndicadoresRrhhController · los números de toda la empresa, para
            //   Gestión Humana y para la Junta. El líder de área no entra:
            //   esto no es de su equipo.
            'rrhh_indicadores' => $puede('rrhh') || $puede('rrhh_orden_contratacion'),
            /*
             * PortalColaboradorController · el espacio propio del empleado.
             *
             * No basta el permiso: `miFicha()` responde 403 a quien no esté
             * enlazado a una ficha de empleado. Y Aracely y Gerencia reciben
             * TODOS los permisos por el sembrador, así que las dos veían
             * «👤 Mi espacio» en el menú y se estrellaban contra ese 403.
             *
             * Es la misma condición que la puerta: permiso Y ficha.
             */
            'portal_colaborador' => $puede('portal_colaborador') && self::tieneFicha($u),
            // AsignacionesController · dotación y herramientas. Lo abren
            //   Gestión Humana (arma el paz y salvo) y el líder (entrega).
            'rrhh_asignaciones' => $puede('rrhh') || $puede('rrhh_requisiciones'),

            // ComprasController (listado de OC) · misma puerta que la gestión:
            //   quien crea una OC tiene que poder ver la lista de las suyas.
            'compras_lista' => $puede('bodega') || $puede('contabilidad') || $puede('compras_oc'),
            /*
             * ComprasGestionController (nueva OC, importacion, reporte, recepcion).
             *
             * La puerta es `esEquipoBodega() || esContable()`: bodega entra para
             * RECIBIR mercancia y contabilidad porque las OC son de
             * Aracely/Contador. El menu pedia solo `bodega`, asi que el Gerente
             * y el Contador PODIAN abrir cuatro pantallas que el menu les
             * escondia — y no habia como llegar sin escribir la URL.
             *
             * Si esta expresion y la del controlador se separan otra vez,
             * `MenuCoincideConAccesoTest` se pone en rojo. Que es como se
             * encontro esto.
             */
            'compras_gestion' => $puede('bodega') || $puede('contabilidad') || $puede('compras_oc'),
            /*
             * Dentro de Compras, tres pantallas tienen casilla propia desde que
             * se cablearon: recepcion, importaciones y el reporte. El menu las
             * ofrece por su casilla, no por el grupo, para que no vuelva a pasar
             * que la lista las muestre y la pantalla las niegue.
             */
            'compras_recepcion' => $puede('compras_recepcion'),
            'compras_importacion' => $puede('compras_importacion'),
            'compras_reportes' => $puede('compras_reportes'),
            'compras_pagos_exterior' => $puede('compras_pagos_exterior'),
            'ubicaciones' => $puede('ubicaciones'),
            // DevolucionProveedorController · esEquipoBodega() || Contador
            // Igual que su controlador: por permiso, no por nombre de rol.
            'devoluciones_proveedor' => $puede('bodega') || $puede('contabilidad'),

            // InventarioController / InventarioUbicacionesController · esEquipoBodega()
            'bodega' => $puede('bodega'),
            // InventarioGestionController (kardex, conteos, alertas, reporte
            //   de stock) · equipo bodega + alistador. Son de CONSULTA: el
            //   alistador las usa todos los días.
            'bodega_operativa' => $puede('bodega') || $puede('vista_alistador'),

            /*
             * Traslados entre bodegas · llave PROPIA (20-nov-2026).
             *
             * Vivía bajo `bodega_operativa`, junto al kardex y los conteos. Pero
             * mover stock no es consultarlo: lo gobierna
             * `User::bodegasAsignadasIds()`, que hereda la responsabilidad de
             * ubicaciones SÓLO si el rol es AdminBodega. Para un alistador
             * devuelve `[]` y la guarda del controlador rechaza siempre.
             *
             * O sea: el menú lo invitaba a la pantalla, lo dejaba abrir el
             * modal, elegir origen, destino y motivo, y al pulsar «Crear» le
             * contestaba «No tenés permiso para hacer eso». Comprobado contra
             * el servidor: 403.
             *
             * El área lo resolvió: mover mercancía entre bodegas lo autoriza el
             * jefe de logística. Así que lo que sobraba era la entrada del
             * menú. El alistador conserva kardex, conteos, alertas y el reporte
             * de stock, que sí puede usar.
             */
            /*
             * Sólo `bodega`, o sea AdminBodega. Root pasa igual, por arriba.
             *
             * La primera versión decía `$puede('bodega') || $puede('traslados')`
             * y destapó una contradicción que ya estaba: `Permisos::MATRIZ`
             * autoriza `traslados` al Gerente, pero el middleware de
             * `InventarioGestionController` sólo deja entrar a Aracely,
             * Alistador y AdminBodega. Con esa llave el Gerente veía el ítem en
             * el menú y recibía 403 al pulsarlo — la prueba
             * `MenuCoincideConAccesoTest` lo cazó de inmediato.
             *
             * Acá el menú refleja QUIÉN PUEDE ENTRAR, que es lo que la persona
             * necesita saber. Si algún día se decide que el Gerente opere
             * traslados, hay que abrirle también el middleware; mientras tanto,
             * el menú no promete lo que la puerta no cumple.
             */
            'traslados_bodega' => $puede('bodega'),

            // ProductosController / JerarquiaSiigoController · puede('productos')
            'catalogo' => $puede('productos'),

            // Contabilidad completa · esContable()
            'contabilidad' => $puede('contabilidad'),

            // GastosController · sólo pide sesión: cualquiera registra un gasto
            //   propio y `esContable()` decide adentro quién aprueba.
            'gastos' => true,

            // BandejaImportacionesController · esAracely()
            'bandeja_importaciones' => $root,

            // Roles, Empresa, Plantillas · esAracely()
            'configuracion' => $root,
            // Reglas de negocio: administracion ve todo; el contador ve
            // solo el grupo contable (el controlador lo filtra).
            'reglas' => $root || $puede('reglas_contables'),
            // SiigoController · esAracely() || Gerente
            'siigo' => $puede('siigo'),

            // El módulo Dropi se opera desde /admin, que ahora es sólo Dropi.
            'dropi' => Permisos::puedeAccederPanel($u),

            // DropiCargaProductosController · puede('dropi_productos')
            'dropi_productos' => $puede('dropi_productos'),
        ];
    }

    /** Sólo las claves que la persona puede ver, para compartir menos datos. */
    public static function clavesDe(?User $u): array
    {
        return array_keys(array_filter(self::permisos($u)));
    }

    /**
     * ¿Está esta cuenta enlazada a una ficha de empleado?
     *
     * Es lo que «Mi espacio» necesita de verdad, además del permiso.
     *
     * Sin memoizar a propósito: un `static` acá sobrevive entre pruebas del
     * mismo proceso y devolvería «no tiene ficha» después de crearla. Es un
     * `exists()` sobre columna indexada y el menú se arma una vez por
     * respuesta; no hay nada que ahorrar.
     */
    private static function tieneFicha(User $u): bool
    {
        return \App\Modules\Rrhh\Models\Empleado::where('user_id', $u->id)->exists();
    }
}
