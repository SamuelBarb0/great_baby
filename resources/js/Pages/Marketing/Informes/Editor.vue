<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft, FileText, Download, Eye, Plus, Trash2, Star, RefreshCw, Pencil, X, RotateCcw } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useEscClose } from '@/composables/useEscClose';

/**
 * Editor del informe mensual: Redes (publicaciones y métricas), Pautas (Meta
 * Ads), Resultados (Mayoristas y Dropi, con lo que trae el ERP) y Textos (lo
 * que propone el sistema, editable). El PDF sale de lo guardado.
 */
const props = defineProps({
    pestana: { type: String, required: true },
    informe: { type: Object, required: true },
    publicaciones: { type: Array, required: true },
    campanas: { type: Array, required: true },
    calculo: { type: Object, required: true },
    textos: { type: Object, required: true },
    catalogos: { type: Object, required: true },
});

const base = computed(() => `/app/marketing/informes/${props.informe.id}`);
const pestanas = [
    { k: 'redes', label: 'Redes sociales' },
    { k: 'pautas', label: 'Pautas (Meta Ads)' },
    { k: 'resultados', label: 'Resultados' },
    { k: 'textos', label: 'Textos del PDF' },
];
const opciones = { preserveScroll: true, preserveState: true };
const errores = ref({});
const conErrores = (despues = () => {}) => ({ ...opciones, onError: (e) => { errores.value = e; }, onSuccess: () => { errores.value = {}; despues(); } });

const n = (v) => (v === null || v === undefined ? '—' : Number(v).toLocaleString('es-CO', { maximumFractionDigits: 2 }));
const pesos = (v) => (v === null || v === undefined ? 'no suministrado' : '$ ' + Math.round(v).toLocaleString('es-CO'));

// ─── métricas de redes ───
const metricas = reactive(JSON.parse(JSON.stringify(props.informe.metricas || {})));
Object.keys(props.catalogos.plataformas).forEach((p) => { if (!metricas[p]) metricas[p] = {}; });
const limpiar = (o) => JSON.parse(JSON.stringify(o, (k, v) => (v === '' ? null : v)));
const guardarMetricas = () => router.put(`${base.value}/metricas`, { metricas: limpiar(metricas) }, conErrores());

// ─── publicaciones ───
const pub = reactive({ abierta: false, id: null, fecha: '', tipo: 'reel', descripcion: '', destacada: false });
useEscClose(computed({ get: () => pub.abierta, set: (v) => { pub.abierta = v; } }));
const imagenPub = ref(null);
const editarPub = (p = null) => {
    Object.assign(pub, p
        ? { abierta: true, id: p.id, fecha: p.fecha, tipo: p.tipo, descripcion: p.descripcion ?? '', destacada: p.destacada }
        : { abierta: true, id: null, fecha: `${props.informe.periodo}-01`, tipo: 'reel', descripcion: '', destacada: false });
    errores.value = {};
};
const guardarPub = () => {
    const d = { fecha: pub.fecha, tipo: pub.tipo, descripcion: pub.descripcion || null, destacada: pub.destacada ? 1 : 0 };
    if (imagenPub.value?.files?.[0]) d.imagen = imagenPub.value.files[0];
    router.post(pub.id ? `/app/marketing/informes/publicacion/${pub.id}` : `${base.value}/publicaciones`, d,
        { ...conErrores(() => { pub.abierta = false; }), forceFormData: true });
};
const quitarPub = (p) => router.delete(`/app/marketing/informes/publicacion/${p.id}`, opciones);
const desdeParrilla = () => router.post(`${base.value}/parrilla`, {}, opciones);

// ─── campañas ───
const vacia = () => ({ id: null, nombre: '', unidad: 'mayoristas', tipo_resultado: 'conversaciones', resultado_otro: '', resultados: '', costo_resultado: '',
    inversion: '', impresiones: '', alcance: '', ctr: '', ctr_tipo: 'ctr', creativo_enlace: '', destacada: false });
const camp = reactive({ abierta: false, ...vacia() });
useEscClose(computed({ get: () => camp.abierta, set: (v) => { camp.abierta = v; } }));
const creativo = ref(null);
const editarCamp = (c = null) => {
    const datos = { ...vacia(), ...(c ? Object.fromEntries(Object.entries(c).map(([k, v]) => [k, v ?? ''])) : {}) };
    Object.assign(camp, datos, { abierta: true, destacada: !!c?.destacada });
    errores.value = {};
};
const guardarCamp = () => {
    const { abierta, id, creativo: _c, ...d } = camp;
    const datos = { ...limpiar(d), destacada: camp.destacada ? 1 : 0 };
    if (creativo.value?.files?.[0]) datos.creativo = creativo.value.files[0];
    router.post(id ? `/app/marketing/informes/campana/${id}` : `${base.value}/campanas`, datos,
        { ...conErrores(() => { camp.abierta = false; }), forceFormData: true });
};
const quitarCamp = (c) => router.delete(`/app/marketing/informes/campana/${c.id}`, opciones);
const calculoDe = (id) => props.calculo.pautas.campanas.find((x) => x.id === id);

// ─── resultados ───
const res = reactive({
    mayoristas: { ventas: '', ventas_descuentos: '', observaciones: '', ...(props.informe.resultados?.mayoristas || {}) },
    dropi: { ventas: '', devoluciones: '', pedidos: '', destacados: '', observaciones: '', ...(props.informe.resultados?.dropi || {}) },
});
const erp = computed(() => props.informe.resultados?.erp || {});
const guardarRes = () => router.put(`${base.value}/resultados`, limpiar(res), conErrores());
const traerErp = () => router.post(`${base.value}/erp`, {}, opciones);

// ─── textos ───
const textos = reactive(Object.fromEntries(Object.entries(props.textos).map(([k, t]) => [k, t.texto])));
watch(() => props.textos, (t) => Object.entries(t).forEach(([k, v]) => { textos[k] = v.texto; }));
const guardarTextos = () => router.put(`${base.value}/textos`, { textos }, opciones);
const restablecer = (k) => router.put(`${base.value}/textos`, { restablecer: k }, opciones);
</script>

<template>
    <Head :title="`Informe ${informe.periodo_label}`"/>
    <AppLayout>
        <div class="space-y-4 max-w-6xl mx-auto">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <Link href="/app/marketing/informes" class="text-sm text-surface-500 flex items-center gap-1 hover:text-brand-600"><ArrowLeft class="h-4 w-4"/>Informes</Link>
                    <h1 class="text-2xl font-bold flex items-center gap-2 mt-1"><FileText class="h-6 w-6 text-brand-600"/>Informe de {{ informe.periodo_label }}</h1>
                    <p v-if="informe.generado_en" class="text-xs text-surface-500">Último PDF: {{ informe.generado_en }}</p>
                </div>
                <div class="flex gap-2">
                    <a :href="`${base}/pdf?ver=1`" target="_blank" rel="noopener" class="btn-ghost border border-brand-300 text-sm"><Eye class="h-4 w-4"/>Ver PDF</a>
                    <a :href="`${base}/pdf`" class="btn-primary text-sm"><Download class="h-4 w-4"/>Descargar PDF</a>
                </div>
            </div>

            <div v-if="$page.props.flash?.success" class="p-3 rounded-lg bg-emerald-500/15 text-emerald-700 text-sm">{{ $page.props.flash.success }}</div>
            <div v-if="$page.props.flash?.error" class="p-3 rounded-lg bg-red-500/15 text-red-700 text-sm">{{ $page.props.flash.error }}</div>
            <ul v-if="Object.keys(errores).length && !pub.abierta && !camp.abierta" class="p-3 rounded-lg bg-red-500/15 text-red-700 text-sm space-y-0.5">
                <li v-for="(m, k) in errores" :key="k">{{ m }}</li>
            </ul>

            <nav class="flex items-center gap-1 border-b border-surface-200 dark:border-surface-800 overflow-x-auto" aria-label="Secciones">
                <Link v-for="p in pestanas" :key="p.k" :href="`${base}?pestana=${p.k}`" preserve-scroll
                      :class="['px-4 py-2 text-sm font-semibold border-b-2 whitespace-nowrap transition',
                               pestana === p.k ? 'border-brand-500 text-brand-600' : 'border-transparent text-surface-500 hover:text-surface-800 dark:hover:text-surface-200']">
                    {{ p.label }}
                </Link>
            </nav>

            <!-- ═══ Redes ═══ -->
            <template v-if="pestana === 'redes'">
                <section class="card p-4 space-y-3" aria-label="Publicaciones">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 class="font-semibold">Publicaciones del mes</h2>
                            <p class="text-xs text-surface-500">
                                {{ calculo.publicaciones.total }} en total ·
                                <template v-for="(l, k, i) in catalogos.tipos_publicacion" :key="k">{{ i ? ' · ' : '' }}{{ calculo.publicaciones.por_tipo[k] }} {{ l.toLowerCase() }}</template>.
                                Las marcadas con estrella van en las páginas de Carrusel y Reels.
                            </p>
                        </div>
                        <div class="flex gap-2">
                            <button @click="desdeParrilla" class="btn-ghost border border-surface-300 dark:border-surface-700 text-sm">Traer de la parrilla</button>
                            <button @click="editarPub()" class="btn-primary text-sm"><Plus class="h-4 w-4"/>Agregar</button>
                        </div>
                    </div>
                    <div class="divide-y divide-surface-100 dark:divide-surface-800">
                        <div v-for="p in publicaciones" :key="p.id" class="py-2 flex items-center gap-3">
                            <img v-if="p.imagen" :src="p.imagen" alt="" class="h-12 w-12 rounded object-cover bg-surface-100"/>
                            <div v-else class="h-12 w-12 rounded bg-surface-100 dark:bg-surface-800 grid place-items-center text-[10px] text-surface-400">sin imagen</div>
                            <div class="min-w-0 flex-1">
                                <div class="text-sm font-semibold flex items-center gap-1">
                                    <Star v-if="p.destacada" class="h-3.5 w-3.5 text-amber-500 fill-amber-400" aria-label="Destacada"/>
                                    {{ catalogos.tipos_publicacion[p.tipo] }} · {{ p.fecha }}
                                    <span v-if="p.de_parrilla" class="text-xs font-normal text-surface-400">· de la parrilla</span>
                                </div>
                                <div class="text-xs text-surface-500 truncate">{{ p.descripcion || 'Sin descripción' }}</div>
                            </div>
                            <button @click="editarPub(p)" class="btn-ghost p-1.5" :aria-label="`Editar ${p.fecha}`"><Pencil class="h-4 w-4"/></button>
                            <button @click="quitarPub(p)" class="btn-ghost p-1.5 hover:text-red-600" :aria-label="`Quitar ${p.fecha}`"><Trash2 class="h-4 w-4"/></button>
                        </div>
                        <p v-if="!publicaciones.length" class="py-4 text-sm text-surface-500 text-center">Sin publicaciones. Agréguelas o tráigalas de la parrilla.</p>
                    </div>
                </section>

                <section class="card p-4 space-y-3" aria-label="Métricas">
                    <div>
                        <h2 class="font-semibold">Métricas</h2>
                        <p class="text-xs text-surface-500">Deje en blanco lo que no tenga: el informe lo dirá «no suministrado». Si pone orgánicas y pagadas, el total se calcula solo.</p>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead><tr class="text-left text-xs text-surface-500"><th class="py-1 pr-3 font-semibold">Métrica</th><th v-for="(l, p) in catalogos.plataformas" :key="p" class="py-1 px-2 font-semibold">{{ l }}</th></tr></thead>
                            <tbody>
                                <tr v-for="(l, m) in catalogos.metricas" :key="m" class="border-t border-surface-100 dark:border-surface-800">
                                    <td class="py-1.5 pr-3">{{ l }}</td>
                                    <td v-for="(_, p) in catalogos.plataformas" :key="p" class="py-1.5 px-2">
                                        <input type="number" :min="m === 'seguidores_variacion' ? null : 0" step="1" v-model="metricas[p][m]" class="input w-full py-1" :aria-label="`${l} ${catalogos.plataformas[p]}`"/>
                                    </td>
                                </tr>
                                <tr class="border-t border-surface-100 dark:border-surface-800">
                                    <td class="py-1.5 pr-3">Interacciones (total de las dos)</td>
                                    <td colspan="2" class="py-1.5 px-2">
                                        <input type="number" min="0" v-model="metricas.interacciones_total" class="input w-full py-1" aria-label="Interacciones (total de las dos)" placeholder="Si lo deja vacío, se suman las dos plataformas"/>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <button @click="guardarMetricas" class="btn-primary text-sm">Guardar métricas</button>
                </section>
            </template>

            <!-- ═══ Pautas ═══ -->
            <template v-else-if="pestana === 'pautas'">
                <section class="grid sm:grid-cols-3 gap-3" aria-label="Totales">
                    <div class="card p-3"><div class="text-xs text-surface-500">Inversión total</div><div class="text-xl font-bold">{{ pesos(calculo.pautas.inversion_total) }}</div>
                        <div v-if="calculo.pautas.inversion_incompleta" class="text-xs text-amber-700">Falta la inversión de alguna campaña</div></div>
                    <div v-for="(u, k) in calculo.pautas.por_unidad" :key="k" class="card p-3">
                        <div class="text-xs text-surface-500">{{ u.label }} · {{ u.campanas }} campañas</div>
                        <div class="text-xl font-bold">{{ pesos(u.inversion) }}</div>
                        <div class="text-xs text-surface-500"><template v-for="(v, t, i) in u.resultados_por_tipo" :key="t">{{ i ? ' · ' : '' }}{{ n(v) }} {{ t.toLowerCase() }}</template></div>
                    </div>
                </section>
                <section class="card p-4 space-y-3" aria-label="Campañas">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 class="font-semibold">Campañas de Meta Ads</h2>
                            <p class="text-xs text-surface-500">La campaña marcada con estrella va en la página de su unidad; si no hay ninguna, va la de mayor inversión.</p>
                        </div>
                        <button @click="editarCamp()" class="btn-primary text-sm"><Plus class="h-4 w-4"/>Agregar campaña</button>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead><tr class="text-left text-xs text-surface-500">
                                <th class="py-1 pr-2 font-semibold">Campaña</th><th class="py-1 px-2 font-semibold">Unidad</th><th class="py-1 px-2 font-semibold text-right">Resultados</th>
                                <th class="py-1 px-2 font-semibold text-right">Costo por resultado</th><th class="py-1 px-2 font-semibold text-right">Inversión</th>
                                <th class="py-1 px-2 font-semibold text-right">Impresiones</th><th class="py-1 px-2 font-semibold text-right">Alcance</th><th class="py-1 px-2 font-semibold text-right">CTR</th><th></th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="c in campanas" :key="c.id" class="border-t border-surface-100 dark:border-surface-800">
                                    <td class="py-1.5 pr-2"><span class="inline-flex items-center gap-1"><Star v-if="c.destacada" class="h-3.5 w-3.5 text-amber-500 fill-amber-400" aria-label="Destacada"/>{{ c.nombre }}</span></td>
                                    <td class="py-1.5 px-2">{{ catalogos.unidades[c.unidad] }}</td>
                                    <td class="py-1.5 px-2 text-right">{{ n(c.resultados) }} <span class="text-xs text-surface-500">{{ calculoDe(c.id)?.resultado_label.toLowerCase() }}</span></td>
                                    <td class="py-1.5 px-2 text-right">{{ pesos(calculoDe(c.id)?.costo_resultado) }}<span v-if="calculoDe(c.id)?.costo_calculado" class="block text-[11px] text-surface-400">calculado</span></td>
                                    <td class="py-1.5 px-2 text-right">{{ pesos(c.inversion) }}</td>
                                    <td class="py-1.5 px-2 text-right">{{ n(c.impresiones) }}</td>
                                    <td class="py-1.5 px-2 text-right">{{ n(c.alcance) }}</td>
                                    <td class="py-1.5 px-2 text-right">{{ c.ctr === null ? '—' : n(c.ctr) + ' %' }}</td>
                                    <td class="py-1.5 pl-2 whitespace-nowrap text-right">
                                        <button @click="editarCamp(c)" class="btn-ghost p-1.5" :aria-label="`Editar ${c.nombre}`"><Pencil class="h-4 w-4"/></button>
                                        <button @click="quitarCamp(c)" class="btn-ghost p-1.5 hover:text-red-600" :aria-label="`Quitar ${c.nombre}`"><Trash2 class="h-4 w-4"/></button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <p v-if="!campanas.length" class="py-4 text-sm text-surface-500 text-center">Sin campañas. Agréguelas como aparecen en el administrador de anuncios de Meta.</p>
                    </div>
                </section>
            </template>

            <!-- ═══ Resultados ═══ -->
            <template v-else-if="pestana === 'resultados'">
                <div class="card p-3 flex flex-wrap items-center justify-between gap-2 text-sm">
                    <span class="text-surface-600">
                        Las cifras en gris vienen del ERP (ventas = ingresos de contabilidad por línea; devoluciones = notas crédito del mes).
                        Escriba una cifra solo si hay que corregirla.
                        <template v-if="calculo.resultados.erp_traido_en"> Traídas el {{ calculo.resultados.erp_traido_en }}.</template>
                    </span>
                    <button @click="traerErp" class="btn-ghost border border-brand-300 text-sm"><RefreshCw class="h-4 w-4"/>Actualizar desde el ERP</button>
                </div>
                <div class="grid md:grid-cols-2 gap-3">
                    <section class="card p-4 space-y-2" aria-label="Mayoristas">
                        <h2 class="font-semibold">Mayoristas</h2>
                        <div class="text-sm">Inversión en campañas: <b>{{ pesos(calculo.resultados.mayoristas.inversion) }}</b> <span class="text-xs text-surface-500">(de la pestaña Pautas)</span></div>
                        <label class="block"><span class="text-xs font-semibold">Ventas registradas</span>
                            <input type="number" min="0" v-model="res.mayoristas.ventas" class="input w-full" :placeholder="erp.mayoristas?.ventas != null ? `ERP: ${pesos(erp.mayoristas.ventas)}` : 'No suministrado'"/></label>
                        <label class="block"><span class="text-xs font-semibold">Ventas con descuentos (si aplica)</span>
                            <input type="number" min="0" v-model="res.mayoristas.ventas_descuentos" class="input w-full"/></label>
                        <label class="block"><span class="text-xs font-semibold">Observaciones del mes</span>
                            <textarea v-model="res.mayoristas.observaciones" rows="3" class="input w-full"></textarea></label>
                    </section>
                    <section class="card p-4 space-y-2" aria-label="E-commerce / Dropi">
                        <h2 class="font-semibold">E-commerce / Dropi</h2>
                        <div class="text-sm">Inversión en campañas: <b>{{ pesos(calculo.resultados.dropi.inversion) }}</b> <span class="text-xs text-surface-500">(de la pestaña Pautas)</span></div>
                        <div class="grid sm:grid-cols-3 gap-2">
                            <label class="block"><span class="text-xs font-semibold">Ventas</span>
                                <input type="number" min="0" v-model="res.dropi.ventas" class="input w-full" :placeholder="erp.dropi?.ventas != null ? `ERP: ${pesos(erp.dropi.ventas)}` : '—'"/></label>
                            <label class="block"><span class="text-xs font-semibold">Devoluciones ($)</span>
                                <input type="number" min="0" v-model="res.dropi.devoluciones" class="input w-full" :placeholder="erp.dropi?.devoluciones != null ? `ERP: ${pesos(erp.dropi.devoluciones)}` : '—'"/></label>
                            <label class="block"><span class="text-xs font-semibold">Pedidos</span>
                                <input type="number" min="0" v-model="res.dropi.pedidos" class="input w-full" :placeholder="erp.dropi?.pedidos != null ? `ERP: ${n(erp.dropi.pedidos)}` : '—'"/></label>
                        </div>
                        <label class="block"><span class="text-xs font-semibold">Productos destacados</span>
                            <input v-model="res.dropi.destacados" class="input w-full" placeholder="Ej.: coche 3 en 1, silla de comer"/></label>
                        <label class="block"><span class="text-xs font-semibold">Observaciones (disponibilidad, llegada de contenedores…)</span>
                            <textarea v-model="res.dropi.observaciones" rows="3" class="input w-full"></textarea></label>
                    </section>
                </div>
                <button @click="guardarRes" class="btn-primary text-sm">Guardar resultados</button>
            </template>

            <!-- ═══ Textos ═══ -->
            <template v-else>
                <p class="text-sm text-surface-500">El sistema arma estos textos con las cifras guardadas, sin inventar datos. Corríjalos aquí; «Restablecer» vuelve al texto propuesto con las cifras de hoy.</p>
                <section v-for="(t, k) in props.textos" :key="k" class="card p-4 space-y-2" :aria-label="t.titulo">
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="font-semibold">{{ t.titulo }} <span v-if="t.editado" class="ml-1 text-xs font-normal text-amber-700">editado</span></h2>
                        <button v-if="t.editado" @click="restablecer(k)" class="btn-ghost text-xs"><RotateCcw class="h-3.5 w-3.5"/>Restablecer</button>
                    </div>
                    <textarea v-model="textos[k]" rows="3" class="input w-full text-sm"></textarea>
                </section>
                <button @click="guardarTextos" class="btn-primary text-sm">Guardar textos</button>
            </template>
        </div>

        <!-- Ventana de publicación -->
        <div v-if="pub.abierta" @click.self="pub.abierta = false" class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
            <form @submit.prevent="guardarPub" class="card p-5 max-w-lg w-full space-y-3" role="dialog" aria-modal="true" aria-label="Publicación">
                <div class="flex justify-between"><h3 class="text-lg font-bold">{{ pub.id ? 'Editar publicación' : 'Nueva publicación' }}</h3>
                    <button type="button" @click="pub.abierta = false" class="btn-ghost p-1" aria-label="Cerrar"><X class="h-5 w-5"/></button></div>
                <div class="grid grid-cols-2 gap-2">
                    <label class="block"><span class="text-xs font-semibold">Fecha</span><input type="date" v-model="pub.fecha" required class="input w-full"/></label>
                    <label class="block"><span class="text-xs font-semibold">Tipo</span>
                        <select v-model="pub.tipo" class="input w-full"><option v-for="(l, k) in catalogos.tipos_publicacion" :key="k" :value="k">{{ l }}</option></select></label>
                </div>
                <label class="block"><span class="text-xs font-semibold">Descripción</span><input v-model="pub.descripcion" maxlength="500" class="input w-full"/></label>
                <label class="block"><span class="text-xs font-semibold">Imagen (JPG o PNG)</span><input ref="imagenPub" type="file" accept="image/jpeg,image/png" class="text-sm block"/></label>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="pub.destacada"/>Destacada (va en la página de Carrusel o Reels)</label>
                <ul v-if="Object.keys(errores).length" class="text-xs text-red-600"><li v-for="(m, k) in errores" :key="k">{{ m }}</li></ul>
                <div class="flex gap-2"><button type="submit" class="btn-primary text-sm">Guardar</button><button type="button" @click="pub.abierta = false" class="btn-ghost text-sm">Cancelar</button></div>
            </form>
        </div>

        <!-- Ventana de campaña -->
        <div v-if="camp.abierta" @click.self="camp.abierta = false" class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
            <form @submit.prevent="guardarCamp" class="card p-5 max-w-2xl w-full max-h-[90vh] overflow-y-auto space-y-3" role="dialog" aria-modal="true" aria-label="Campaña">
                <div class="flex justify-between"><h3 class="text-lg font-bold">{{ camp.id ? 'Editar campaña' : 'Nueva campaña' }}</h3>
                    <button type="button" @click="camp.abierta = false" class="btn-ghost p-1" aria-label="Cerrar"><X class="h-5 w-5"/></button></div>
                <label class="block"><span class="text-xs font-semibold">Nombre (como aparece en Meta Ads)</span><input v-model="camp.nombre" required maxlength="200" class="input w-full"/></label>
                <div class="grid sm:grid-cols-3 gap-2">
                    <label class="block"><span class="text-xs font-semibold">Unidad de negocio</span>
                        <select v-model="camp.unidad" class="input w-full"><option v-for="(l, k) in catalogos.unidades" :key="k" :value="k">{{ l }}</option></select></label>
                    <label class="block"><span class="text-xs font-semibold">Tipo de resultado</span>
                        <select v-model="camp.tipo_resultado" class="input w-full"><option v-for="(l, k) in catalogos.tipos_resultado" :key="k" :value="k">{{ l }}</option></select></label>
                    <div v-if="camp.tipo_resultado === 'otro'"><label class="text-xs font-semibold">¿Cuál?</label><input v-model="camp.resultado_otro" maxlength="60" class="input w-full" aria-label="¿Cuál resultado?"/></div>
                </div>
                <div class="grid sm:grid-cols-3 gap-2">
                    <label class="block"><span class="text-xs font-semibold">Resultados</span><input type="number" min="0" v-model="camp.resultados" class="input w-full"/></label>
                    <label class="block"><span class="text-xs font-semibold">Inversión ($)</span><input type="number" min="0" step="any" v-model="camp.inversion" class="input w-full"/></label>
                    <label class="block"><span class="text-xs font-semibold">Costo por resultado ($)</span><input type="number" min="0" step="any" v-model="camp.costo_resultado" class="input w-full" placeholder="Si lo deja vacío, se calcula"/></label>
                    <label class="block"><span class="text-xs font-semibold">Impresiones</span><input type="number" min="0" v-model="camp.impresiones" class="input w-full"/></label>
                    <label class="block"><span class="text-xs font-semibold">Alcance</span><input type="number" min="0" v-model="camp.alcance" class="input w-full"/></label>
                    <div><label class="text-xs font-semibold">CTR (%)</label>
                        <div class="flex gap-1"><input type="number" min="0" max="100" step="any" v-model="camp.ctr" class="input w-full" aria-label="CTR (%)"/>
                            <select v-model="camp.ctr_tipo" class="input" aria-label="Tipo de CTR"><option value="ctr">CTR</option><option value="ctr_unico">Único</option></select></div></div>
                </div>
                <div class="grid sm:grid-cols-2 gap-2">
                    <label class="block"><span class="text-xs font-semibold">Creativo destacado (JPG o PNG)</span><input ref="creativo" type="file" accept="image/jpeg,image/png" class="text-sm block"/></label>
                    <label class="block"><span class="text-xs font-semibold">o enlace del video</span><input v-model="camp.creativo_enlace" class="input w-full" placeholder="https://…"/></label>
                </div>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="camp.destacada"/>Es la campaña principal de su unidad (va en su página del PDF)</label>
                <ul v-if="Object.keys(errores).length" class="text-xs text-red-600"><li v-for="(m, k) in errores" :key="k">{{ m }}</li></ul>
                <div class="flex gap-2"><button type="submit" class="btn-primary text-sm">Guardar</button><button type="button" @click="camp.abierta = false" class="btn-ghost text-sm">Cancelar</button></div>
            </form>
        </div>
    </AppLayout>
</template>
