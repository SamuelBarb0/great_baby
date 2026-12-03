<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { Inbox, Plus, X, CalendarDays, Paperclip, ArrowRight } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useEscClose } from '@/composables/useEscClose';
import SelectorRelacionado from '../Tareas/SelectorRelacionado.vue';
import VentanaSolicitud from './VentanaSolicitud.vue';

/**
 * «Solicitudes» entre áreas (3-dic-2026, «Requerimientos Marketing V5», 3 y 4):
 * lo que le piden a mi área, lo que pedimos y el historial. Cada una se abre
 * con ?abierta=ID para poder enlazarla desde los avisos y los contenedores.
 */
const props = defineProps({
    vista: { type: String, required: true },
    datos: { type: Object, required: true },
    abierta: { type: Object, default: null },
    mis_areas: { type: Array, required: true },
    miembros: { type: Object, required: true },
    puede_crear_tarea: Boolean,
    equipo_tareas: { type: Array, default: () => [] },
    nueva: { type: Object, default: null },
    catalogos: { type: Object, required: true },
});

const page = usePage();
const query = () => Object.fromEntries(new URLSearchParams((page.url.split('?')[1]) || ''));

const pestanas = [
    { k: 'bandeja', label: 'Para mi área' },
    { k: 'enviadas', label: 'Las que pedimos' },
    { k: 'historial', label: 'Historial' },
];

// ─── ventana de una solicitud ───
const abrir = (s) => router.get('/app/solicitudes', { ...query(), abierta: s.id }, { only: ['abierta'], preserveState: true, preserveScroll: true, replace: true });
const cerrar = () => {
    const q = query();
    delete q.abierta;
    router.get('/app/solicitudes', q, { preserveState: true, preserveScroll: true, replace: true });
};

// ─── nueva solicitud ───
const formulario = ref(false);
useEscClose(formulario);
const nuevo = reactive({});
const errores = ref({});
const enviando = ref(false);
const archivos = ref(null);
const etiquetaRelacionado = ref(null);
const abrirFormulario = (previo = null) => {
    const para = previo?.area_responsable ?? Object.keys(props.catalogos.areas).find((a) => !props.mis_areas.includes(a)) ?? 'compras';
    Object.assign(nuevo, {
        asunto: '', descripcion: '',
        area_solicitante: props.mis_areas[0] ?? null,
        area_responsable: para,
        responsable_id: null, fecha_requerida: '', prioridad: 'normal', unidad: 'transversal',
        relacionado_tipo: previo?.relacionado_tipo ?? null, relacionado_id: previo?.relacionado_id ?? null, enlace: '',
    });
    etiquetaRelacionado.value = previo?.etiqueta ?? null;
    errores.value = {};
    formulario.value = true;
};
onMounted(() => { if (props.nueva) abrirFormulario(props.nueva); });
watch(() => nuevo.area_responsable, () => { nuevo.responsable_id = null; });
const enviar = () => {
    if (enviando.value) return;
    enviando.value = true;
    router.post('/app/solicitudes', {
        ...nuevo,
        descripcion: nuevo.descripcion || null,
        fecha_requerida: nuevo.fecha_requerida || null,
        enlace: nuevo.enlace || null,
        archivos: archivos.value?.files ? Array.from(archivos.value.files) : [],
    }, {
        forceFormData: true, preserveScroll: true,
        onSuccess: () => {
            if (page.props.flash?.error) return;
            formulario.value = false;
            // Si llegó desde un contenedor, se quita ?nueva para no volver a abrirlo.
            if (props.nueva) router.get('/app/solicitudes', { vista: 'enviadas' }, { replace: true });
        },
        onError: (e) => { errores.value = e; },
        onFinish: () => { enviando.value = false; },
    });
};

// ─── historial ───
const filtros = reactive({ ...(props.datos.filtros ?? {}) });
const filtrar = () => {
    const q = Object.fromEntries(Object.entries(filtros).filter(([, v]) => v !== null && v !== ''));
    router.get('/app/solicitudes', { vista: 'historial', ...q }, { preserveState: true, preserveScroll: true });
};
const limpiar = () => { Object.keys(filtros).forEach((k) => { filtros[k] = null; }); filtrar(); };

const vacio = computed(() => ({
    bandeja: 'Nada pendiente para su área.',
    enviadas: 'Su área no tiene solicitudes abiertas ni cerradas en el último mes.',
    historial: 'Nada con esos filtros.',
}[props.vista]));

const COLOR_ESTADO = {
    pendiente: 'bg-sky-600', aceptada: 'bg-emerald-600', en_proceso: 'bg-amber-500', requiere_info: 'bg-violet-600',
    finalizada: 'bg-emerald-700', rechazada: 'bg-surface-500', retenida: 'bg-red-600',
};
const BORDE_PRIORIDAD = { urgente: 'border-red-500', alta: 'border-amber-400', normal: 'border-transparent' };
</script>

<template>
    <Head title="Solicitudes"/>
    <AppLayout>
        <div class="space-y-4 max-w-6xl mx-auto">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 class="text-2xl font-bold flex items-center gap-2"><Inbox class="h-6 w-6 text-brand-600"/>Solicitudes</h1>
                    <p class="text-sm text-surface-500 mt-1">Lo que un área le pide a otra, con su respuesta y su historial.</p>
                </div>
                <button v-if="mis_areas.length" @click="abrirFormulario()" class="btn-primary text-sm"><Plus class="h-4 w-4"/>Nueva solicitud</button>
            </div>

            <div v-if="$page.props.flash?.success && !abierta" class="p-3 rounded-lg bg-emerald-500/15 border-l-4 border-emerald-500 text-emerald-700 text-sm">{{ $page.props.flash.success }}</div>
            <div v-if="$page.props.flash?.error && !abierta && !formulario" class="p-3 rounded-lg bg-red-500/15 border-l-4 border-red-500 text-red-700 text-sm">{{ $page.props.flash.error }}</div>

            <nav class="flex items-center gap-1 border-b border-surface-200 dark:border-surface-800 overflow-x-auto" aria-label="Vistas">
                <Link v-for="p in pestanas" :key="p.k" :href="`/app/solicitudes?vista=${p.k}`" preserve-scroll
                      :class="['px-4 py-2 text-sm font-semibold border-b-2 whitespace-nowrap transition',
                               vista === p.k ? 'border-brand-500 text-brand-600' : 'border-transparent text-surface-500 hover:text-surface-800 dark:hover:text-surface-200']">
                    {{ p.label }}
                </Link>
            </nav>

            <form v-if="vista === 'historial'" @submit.prevent="filtrar" class="card p-3 grid sm:grid-cols-2 lg:grid-cols-4 gap-2 items-end text-sm">
                <div class="lg:col-span-2"><label class="text-xs font-semibold">Buscar</label><input v-model="filtros.q" class="input w-full" placeholder="Número o asunto"/></div>
                <div>
                    <label class="text-xs font-semibold">Área</label>
                    <select v-model="filtros.area" class="input w-full"><option :value="null">Todas</option><option v-for="(l, k) in catalogos.areas" :key="k" :value="k">{{ l }}</option></select>
                </div>
                <div>
                    <label class="text-xs font-semibold">Estado</label>
                    <select v-model="filtros.estado" class="input w-full"><option :value="null">Todos</option><option v-for="(l, k) in catalogos.estados" :key="k" :value="k">{{ l }}</option></select>
                </div>
                <div class="flex gap-2 lg:col-span-4">
                    <button type="submit" class="btn-primary text-sm">Filtrar</button>
                    <button type="button" @click="limpiar" class="btn-ghost text-sm">Limpiar</button>
                    <span class="ml-auto self-center text-xs text-surface-500">{{ datos.paginacion.total }} solicitudes</span>
                </div>
            </form>

            <section class="card divide-y divide-surface-100 dark:divide-surface-800" :aria-label="pestanas.find((p) => p.k === vista)?.label">
                <button v-for="s in datos.filas" :key="s.id" type="button" @click="abrir(s)"
                        :class="['w-full text-left p-3 flex flex-wrap items-center justify-between gap-3 hover:bg-surface-50 dark:hover:bg-surface-800/50 border-l-4', BORDE_PRIORIDAD[s.prioridad]]">
                    <div class="min-w-0">
                        <div class="text-xs text-surface-500 flex flex-wrap items-center gap-1">
                            <b class="text-surface-700 dark:text-surface-300">{{ s.numero }}</b>
                            · {{ s.de }} <ArrowRight class="h-3 w-3"/> {{ s.para }}
                            <span v-if="s.responsable">· {{ s.responsable.nombre }}</span>
                        </div>
                        <div class="font-semibold text-sm truncate">{{ s.asunto }}</div>
                        <div v-if="s.relacionado" class="text-xs text-surface-500 truncate">{{ s.relacionado.etiqueta }}</div>
                        <div v-if="s.motivo" class="text-xs text-violet-700 truncate">{{ s.motivo }}</div>
                    </div>
                    <div class="flex items-center gap-3 shrink-0 text-xs">
                        <span v-if="s.adjuntos" class="text-surface-500 flex items-center gap-0.5"><Paperclip class="h-3 w-3"/>{{ s.adjuntos }}</span>
                        <span v-if="s.fecha_requerida" class="flex items-center gap-1" :class="s.vencida ? 'text-red-600 font-semibold' : 'text-surface-500'"><CalendarDays class="h-3 w-3"/>{{ s.fecha_requerida }}</span>
                        <span class="text-white px-2 py-0.5 rounded-full" :class="COLOR_ESTADO[s.estado]">{{ s.estado_label }}</span>
                    </div>
                </button>
                <p v-if="!datos.filas.length" class="p-6 text-center text-sm text-surface-500">{{ vacio }}</p>
            </section>

            <div v-if="vista === 'historial' && datos.paginacion.ultima > 1" class="flex items-center justify-center gap-3 text-sm">
                <Link v-if="datos.paginacion.anterior" :href="datos.paginacion.anterior" preserve-scroll class="btn-ghost text-sm">← Anterior</Link>
                <span class="text-surface-500">Página {{ datos.paginacion.actual }} de {{ datos.paginacion.ultima }}</span>
                <Link v-if="datos.paginacion.siguiente" :href="datos.paginacion.siguiente" preserve-scroll class="btn-ghost text-sm">Siguiente →</Link>
            </div>
        </div>

        <!-- Nueva solicitud -->
        <div v-if="formulario" @click.self="formulario = false" class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
            <form @submit.prevent="enviar" class="card p-5 max-w-xl w-full max-h-[90vh] overflow-y-auto space-y-3" role="dialog" aria-modal="true" aria-label="Nueva solicitud">
                <div class="flex justify-between gap-3">
                    <h3 class="text-lg font-bold">Nueva solicitud</h3>
                    <button type="button" @click="formulario = false" class="btn-ghost p-1 h-fit" aria-label="Cerrar"><X class="h-5 w-5"/></button>
                </div>
                <div v-if="$page.props.flash?.error" class="p-2 rounded bg-red-500/15 text-red-700 text-sm">{{ $page.props.flash.error }}</div>

                <div class="grid sm:grid-cols-2 gap-2">
                    <div>
                        <label class="text-xs font-semibold">Pide</label>
                        <select v-model="nuevo.area_solicitante" class="input w-full"><option v-for="a in mis_areas" :key="a" :value="a">{{ catalogos.areas[a] }}</option></select>
                    </div>
                    <div>
                        <label class="text-xs font-semibold">Para el área</label>
                        <select v-model="nuevo.area_responsable" class="input w-full"><option v-for="(l, k) in catalogos.areas" :key="k" :value="k">{{ l }}</option></select>
                        <p v-if="errores.area_responsable" class="text-xs text-red-600">{{ errores.area_responsable }}</p>
                    </div>
                </div>
                <div>
                    <label class="text-xs font-semibold">Asunto</label>
                    <input v-model="nuevo.asunto" class="input w-full" maxlength="160" required placeholder="Ej.: Fichas técnicas de las sillas del contenedor 12"/>
                    <p v-if="errores.asunto" class="text-xs text-red-600">{{ errores.asunto }}</p>
                </div>
                <div>
                    <label class="text-xs font-semibold">Descripción</label>
                    <textarea v-model="nuevo.descripcion" rows="4" class="input w-full" placeholder="Qué necesita, para qué y en qué formato"></textarea>
                </div>
                <div class="grid sm:grid-cols-2 gap-2">
                    <div>
                        <label class="text-xs font-semibold">Responsable (opcional)</label>
                        <select v-model="nuevo.responsable_id" class="input w-full">
                            <option :value="null">Quien la tome en el área</option>
                            <option v-for="u in miembros[nuevo.area_responsable] ?? []" :key="u.id" :value="u.id">{{ u.nombre }}</option>
                        </select>
                        <p v-if="errores.responsable_id" class="text-xs text-red-600">{{ errores.responsable_id }}</p>
                    </div>
                    <div>
                        <label class="text-xs font-semibold">Se necesita para</label>
                        <input type="date" v-model="nuevo.fecha_requerida" class="input w-full"/>
                    </div>
                    <div>
                        <label class="text-xs font-semibold">Prioridad</label>
                        <select v-model="nuevo.prioridad" class="input w-full"><option v-for="(l, k) in catalogos.prioridades" :key="k" :value="k">{{ l }}</option></select>
                    </div>
                    <div>
                        <label class="text-xs font-semibold">Unidad de negocio</label>
                        <select v-model="nuevo.unidad" class="input w-full"><option v-for="(l, k) in catalogos.unidades" :key="k" :value="k">{{ l }}</option></select>
                    </div>
                </div>
                <div>
                    <label class="text-xs font-semibold">Relacionada con</label>
                    <SelectorRelacionado :tipos="catalogos.relacionables" url="/app/solicitudes/relacionables" :etiqueta="etiquetaRelacionado"
                                         v-model:tipo="nuevo.relacionado_tipo" v-model:id="nuevo.relacionado_id"/>
                    <p v-if="errores.relacionado_id" class="text-xs text-red-600">{{ errores.relacionado_id }}</p>
                </div>
                <div>
                    <label class="text-xs font-semibold">Adjuntos (opcional)</label>
                    <div class="grid sm:grid-cols-2 gap-2 items-center">
                        <input ref="archivos" type="file" multiple class="text-sm"/>
                        <input v-model="nuevo.enlace" class="input w-full" placeholder="o un enlace (Drive, Canva…)"/>
                    </div>
                    <p v-for="(m, k) in Object.fromEntries(Object.entries(errores).filter(([k]) => k.startsWith('archivos') || k === 'enlace'))" :key="k" class="text-xs text-red-600">{{ m }}</p>
                </div>
                <div class="flex gap-2 pt-1">
                    <button type="submit" :disabled="enviando" class="btn-primary text-sm disabled:opacity-50">{{ enviando ? 'Enviando…' : 'Enviar solicitud' }}</button>
                    <button type="button" @click="formulario = false" class="btn-ghost text-sm">Cancelar</button>
                </div>
            </form>
        </div>

        <VentanaSolicitud v-if="abierta" :s="abierta" :miembros="miembros" :catalogos="catalogos"
                          :puede-crear-tarea="puede_crear_tarea" :equipo-tareas="equipo_tareas" @cerrar="cerrar"/>
    </AppLayout>
</template>
