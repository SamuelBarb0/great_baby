<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ClipboardList, Plus, PenLine, X, Rocket, CalendarDays, ChevronDown, ChevronRight } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useEscClose } from '@/composables/useEscClose';
import FilaTarea from './FilaTarea.vue';
import VentanaTarea from './VentanaTarea.vue';
import SelectorRelacionado from './SelectorRelacionado.vue';

/**
 * «Tareas» (3-dic-2026, «Requerimientos Marketing V5», punto 2): lo asignado y
 * lo que cada quien anota que hizo. Cuatro vistas —Mis tareas, Actividades
 * registradas, Seguimiento del equipo (quien dirige) e Historial— y una
 * ventana por tarea, que se abre con ?abierta=ID para poder enlazarla desde
 * los avisos.
 */
const props = defineProps({
    vista: { type: String, required: true },
    datos: { type: Object, required: true },
    abierta: { type: Object, default: null },
    dirige: Boolean,
    yo: { type: Number, required: true },
    equipo: { type: Array, required: true },
    catalogos: { type: Object, required: true },
});

const page = usePage();
const query = () => Object.fromEntries(new URLSearchParams((page.url.split('?')[1]) || ''));

const pestanas = computed(() => [
    { k: 'mias', label: 'Mis tareas' },
    { k: 'actividades', label: 'Actividades registradas' },
    ...(props.dirige ? [{ k: 'equipo', label: 'Seguimiento del equipo' }] : []),
    { k: 'historial', label: 'Historial' },
]);

// ─── ventana de una tarea ───
const abrir = (t) => router.get('/app/tareas', { ...query(), abierta: t.id }, { only: ['abierta'], preserveState: true, preserveScroll: true, replace: true });
const cerrar = () => {
    const q = query();
    delete q.abierta;
    router.get('/app/tareas', q, { preserveState: true, preserveScroll: true, replace: true });
};

// ─── nueva tarea / registrar actividad ───
const hoy = () => new Date().toLocaleDateString('en-CA');
const formulario = ref(null); // 'tarea' | 'actividad' | null
useEscClose(formulario);
const nuevo = reactive({});
const errores = ref({});
const enviando = ref(false);
const archivos = ref(null);
const abrirFormulario = (tipo) => {
    Object.assign(nuevo, {
        titulo: '', detalle: '', unidad: 'transversal', prioridad: 'normal', requiere_aprobacion: false,
        responsable_id: props.equipo.find((u) => u.id !== props.yo)?.id ?? props.yo,
        fecha: tipo === 'actividad' ? hoy() : '',
        area: 'contenido', estado: 'realizada',
        relacionado_tipo: null, relacionado_id: null, enlace: '',
    });
    errores.value = {};
    formulario.value = tipo;
};
const minFechaActividad = computed(() => {
    if (!props.catalogos.dias_atras_actividad) return null;
    const d = new Date();
    d.setDate(d.getDate() - props.catalogos.dias_atras_actividad);
    return d.toLocaleDateString('en-CA');
});
const enviar = () => {
    if (enviando.value) return;
    enviando.value = true;
    const tarea = formulario.value === 'tarea';
    const d = {
        titulo: nuevo.titulo, detalle: nuevo.detalle || null, unidad: nuevo.unidad, fecha: nuevo.fecha || null,
        relacionado_tipo: nuevo.relacionado_tipo, relacionado_id: nuevo.relacionado_id,
        enlace: nuevo.enlace || null,
        archivos: archivos.value?.files ? Array.from(archivos.value.files) : [],
        ...(tarea
            ? { responsable_id: nuevo.responsable_id, prioridad: nuevo.prioridad, requiere_aprobacion: nuevo.requiere_aprobacion ? 1 : 0 }
            : { area: nuevo.area, estado: nuevo.estado }),
    };
    router.post(tarea ? '/app/tareas' : '/app/tareas/actividad', d, {
        forceFormData: true, preserveScroll: true,
        onSuccess: () => { if (!page.props.flash?.error) formulario.value = null; },
        onError: (e) => { errores.value = e; },
        onFinish: () => { enviando.value = false; },
    });
};

// ─── seguimiento del equipo ───
const desplegados = ref({});
const alternar = (id) => { desplegados.value[id] = !desplegados.value[id]; };

// ─── historial ───
const filtros = reactive({ ...(props.datos.filtros ?? {}) });
const estadosFiltro = computed(() => ({ ...props.catalogos.estados_tarea, ...props.catalogos.estados_actividad }));
const filtrar = () => {
    const q = Object.fromEntries(Object.entries(filtros).filter(([, v]) => v !== null && v !== ''));
    router.get('/app/tareas', { vista: 'historial', ...q }, { preserveState: true, preserveScroll: true });
};
const limpiar = () => { Object.keys(filtros).forEach((k) => { filtros[k] = null; }); filtrar(); };

const LISTA_TARJETA = { por_hacer: 'Por hacer', en_proceso: 'En proceso', pendiente_aprobacion: 'Pendiente de aprobación', bloqueado: 'Bloqueado' };
</script>

<template>
    <Head title="Tareas"/>
    <AppLayout>
        <div class="space-y-4 max-w-6xl mx-auto">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 class="text-2xl font-bold flex items-center gap-2"><ClipboardList class="h-6 w-6 text-brand-600"/>Tareas</h1>
                    <p class="text-sm text-surface-500 mt-1">Lo que le asignaron y lo que usted anota que hizo.</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button @click="abrirFormulario('actividad')" class="btn-ghost border border-brand-300 text-sm"><PenLine class="h-4 w-4"/>Registrar actividad</button>
                    <button v-if="dirige" @click="abrirFormulario('tarea')" class="btn-primary text-sm"><Plus class="h-4 w-4"/>Nueva tarea</button>
                </div>
            </div>

            <div v-if="$page.props.flash?.success && !abierta" class="p-3 rounded-lg bg-emerald-500/15 border-l-4 border-emerald-500 text-emerald-700 text-sm">{{ $page.props.flash.success }}</div>
            <div v-if="$page.props.flash?.error && !abierta" class="p-3 rounded-lg bg-red-500/15 border-l-4 border-red-500 text-red-700 text-sm">{{ $page.props.flash.error }}</div>

            <nav class="flex items-center gap-1 border-b border-surface-200 dark:border-surface-800 overflow-x-auto" aria-label="Vistas">
                <Link v-for="p in pestanas" :key="p.k" :href="`/app/tareas?vista=${p.k}`" preserve-scroll
                      :class="['px-4 py-2 text-sm font-semibold border-b-2 whitespace-nowrap transition',
                               vista === p.k ? 'border-brand-500 text-brand-600' : 'border-transparent text-surface-500 hover:text-surface-800 dark:hover:text-surface-200']">
                    {{ p.label }}
                </Link>
            </nav>

            <!-- Mis tareas -->
            <template v-if="vista === 'mias'">
                <section class="card divide-y divide-surface-100 dark:divide-surface-800" aria-label="Mis tareas">
                    <FilaTarea v-for="t in datos.tareas" :key="t.id" :t="t" @abrir="abrir"/>
                    <p v-if="!datos.tareas.length" class="p-6 text-center text-sm text-surface-500">No tiene tareas asignadas. Lo que haga por su cuenta, anótelo con «Registrar actividad».</p>
                </section>
                <section v-if="datos.tarjetas.length" class="space-y-2" aria-label="En Lanzamientos">
                    <h2 class="text-sm font-semibold flex items-center gap-1 text-surface-600"><Rocket class="h-4 w-4"/>Tarjetas de Lanzamientos a su nombre</h2>
                    <div class="card divide-y divide-surface-100 dark:divide-surface-800">
                        <Link v-for="c in datos.tarjetas" :key="c.id" :href="c.url" class="p-3 flex flex-wrap items-center justify-between gap-2 hover:bg-surface-50 dark:hover:bg-surface-800/50">
                            <div>
                                <div class="font-semibold text-sm">{{ c.titulo }}</div>
                                <div class="text-xs text-surface-500">Contenedor {{ c.contenedor || '—' }} · {{ LISTA_TARJETA[c.lista] }}</div>
                            </div>
                            <span v-if="c.vence_en" class="text-xs flex items-center gap-1" :class="c.vencida ? 'text-red-600 font-semibold' : 'text-surface-500'"><CalendarDays class="h-3 w-3"/>{{ c.vence_en }}</span>
                        </Link>
                    </div>
                </section>
            </template>

            <!-- Actividades registradas -->
            <section v-else-if="vista === 'actividades'" class="card divide-y divide-surface-100 dark:divide-surface-800" aria-label="Actividades registradas">
                <FilaTarea v-for="t in datos.actividades" :key="t.id" :t="t" @abrir="abrir"/>
                <p v-if="!datos.actividades.length" class="p-6 text-center text-sm text-surface-500">Todavía no ha registrado actividades en los últimos 60 días.</p>
            </section>

            <!-- Seguimiento del equipo -->
            <template v-else-if="vista === 'equipo'">
                <div class="grid md:grid-cols-3 gap-3">
                    <section class="card overflow-hidden" aria-label="Pendientes de aprobación">
                        <header class="px-3 py-2 bg-violet-600 text-white text-sm font-bold flex justify-between"><span>Pendientes de aprobación</span><span>{{ datos.por_aprobar.length }}</span></header>
                        <div class="divide-y divide-surface-100 dark:divide-surface-800 max-h-80 overflow-y-auto">
                            <FilaTarea v-for="t in datos.por_aprobar" :key="t.id" :t="t" con-responsable @abrir="abrir"/>
                            <p v-if="!datos.por_aprobar.length" class="p-3 text-xs text-surface-500">Nada esperando su aprobación.</p>
                        </div>
                    </section>
                    <section class="card overflow-hidden" aria-label="Retenidas">
                        <header class="px-3 py-2 bg-red-600 text-white text-sm font-bold flex justify-between"><span>Retenidas / bloqueadas</span><span>{{ datos.bloqueadas.length }}</span></header>
                        <div class="divide-y divide-surface-100 dark:divide-surface-800 max-h-80 overflow-y-auto">
                            <FilaTarea v-for="t in datos.bloqueadas" :key="t.id" :t="t" con-responsable @abrir="abrir"/>
                            <p v-if="!datos.bloqueadas.length" class="p-3 text-xs text-surface-500">Ninguna retenida.</p>
                        </div>
                    </section>
                    <section class="card overflow-hidden" aria-label="Vencidas">
                        <header class="px-3 py-2 bg-amber-500 text-white text-sm font-bold flex justify-between"><span>Vencidas</span><span>{{ datos.vencidas.length }}</span></header>
                        <div class="divide-y divide-surface-100 dark:divide-surface-800 max-h-80 overflow-y-auto">
                            <FilaTarea v-for="t in datos.vencidas" :key="t.id" :t="t" con-responsable @abrir="abrir"/>
                            <p v-if="!datos.vencidas.length" class="p-3 text-xs text-surface-500">Nada vencido.</p>
                        </div>
                    </section>
                </div>

                <section class="card divide-y divide-surface-100 dark:divide-surface-800" aria-label="Por integrante">
                    <div v-for="p in datos.personas" :key="p.id">
                        <button type="button" @click="alternar(p.id)" class="w-full p-3 flex flex-wrap items-center justify-between gap-3 text-left hover:bg-surface-50 dark:hover:bg-surface-800/50">
                            <span class="font-semibold flex items-center gap-1">
                                <component :is="desplegados[p.id] ? ChevronDown : ChevronRight" class="h-4 w-4"/>{{ p.nombre }}
                            </span>
                            <span class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-surface-600">
                                <span>Por hacer <b>{{ p.conteo.por_hacer }}</b></span>
                                <span>En proceso <b>{{ p.conteo.en_proceso }}</b></span>
                                <span :class="p.conteo.pendiente_aprobacion ? 'text-violet-700' : ''">Por aprobar <b>{{ p.conteo.pendiente_aprobacion }}</b></span>
                                <span :class="p.conteo.bloqueado ? 'text-red-700' : ''">Retenidas <b>{{ p.conteo.bloqueado }}</b></span>
                                <span :class="p.conteo.vencidas ? 'text-red-600 font-semibold' : ''">Vencidas <b>{{ p.conteo.vencidas }}</b></span>
                                <span>Finalizadas (7 días) <b>{{ p.conteo.finalizadas_semana }}</b></span>
                                <span class="text-sky-700">Actividades (7 días) <b>{{ p.conteo.actividades_semana }}</b></span>
                            </span>
                        </button>
                        <div v-if="desplegados[p.id]" class="pl-6 pb-3 space-y-2">
                            <div class="divide-y divide-surface-100 dark:divide-surface-800 border border-surface-100 dark:border-surface-800 rounded-lg">
                                <FilaTarea v-for="t in p.tareas" :key="t.id" :t="t" @abrir="abrir"/>
                                <FilaTarea v-for="t in p.actividades" :key="'a' + t.id" :t="t" @abrir="abrir"/>
                                <p v-if="!p.tareas.length && !p.actividades.length" class="p-3 text-xs text-surface-500">Sin tareas abiertas ni actividades esta semana.</p>
                            </div>
                        </div>
                    </div>
                    <p v-if="!datos.personas.length" class="p-6 text-center text-sm text-surface-500">Nadie tiene acceso a Tareas todavía. Se da desde Roles.</p>
                </section>
            </template>

            <!-- Historial -->
            <template v-else-if="vista === 'historial'">
                <form @submit.prevent="filtrar" class="card p-3 grid sm:grid-cols-2 lg:grid-cols-4 gap-2 items-end text-sm">
                    <div class="lg:col-span-2"><label class="text-xs font-semibold">Buscar</label><input v-model="filtros.q" class="input w-full" placeholder="Nombre o detalle"/></div>
                    <div v-if="dirige">
                        <label class="text-xs font-semibold">Persona</label>
                        <select v-model="filtros.persona" class="input w-full"><option :value="null">Todo el equipo</option><option v-for="u in equipo" :key="u.id" :value="u.id">{{ u.nombre }}</option></select>
                    </div>
                    <div>
                        <label class="text-xs font-semibold">Tipo</label>
                        <select v-model="filtros.tipo" class="input w-full"><option :value="null">Tareas y actividades</option><option value="tarea">Tareas asignadas</option><option value="actividad">Actividades registradas</option></select>
                    </div>
                    <div><label class="text-xs font-semibold">Desde</label><input type="date" v-model="filtros.desde" class="input w-full"/></div>
                    <div><label class="text-xs font-semibold">Hasta</label><input type="date" v-model="filtros.hasta" class="input w-full"/></div>
                    <div>
                        <label class="text-xs font-semibold">Unidad de negocio</label>
                        <select v-model="filtros.unidad" class="input w-full"><option :value="null">Todas</option><option v-for="(l, k) in catalogos.unidades" :key="k" :value="k">{{ l }}</option></select>
                    </div>
                    <div>
                        <label class="text-xs font-semibold">Estado</label>
                        <select v-model="filtros.estado" class="input w-full"><option :value="null">Todos</option><option v-for="(l, k) in estadosFiltro" :key="k" :value="k">{{ l }}</option></select>
                    </div>
                    <div class="flex gap-2 lg:col-span-4">
                        <button type="submit" class="btn-primary text-sm">Filtrar</button>
                        <button type="button" @click="limpiar" class="btn-ghost text-sm">Limpiar</button>
                        <span class="ml-auto self-center text-xs text-surface-500">{{ datos.paginacion.total }} registros · la fecha es la de entrega (tareas) o la del día (actividades)</span>
                    </div>
                </form>
                <section class="card divide-y divide-surface-100 dark:divide-surface-800" aria-label="Historial">
                    <FilaTarea v-for="t in datos.filas" :key="t.id" :t="t" :con-responsable="dirige" @abrir="abrir"/>
                    <p v-if="!datos.filas.length" class="p-6 text-center text-sm text-surface-500">Nada con esos filtros.</p>
                </section>
                <div v-if="datos.paginacion.ultima > 1" class="flex items-center justify-center gap-3 text-sm">
                    <Link v-if="datos.paginacion.anterior" :href="datos.paginacion.anterior" preserve-scroll class="btn-ghost text-sm">← Anterior</Link>
                    <span class="text-surface-500">Página {{ datos.paginacion.actual }} de {{ datos.paginacion.ultima }}</span>
                    <Link v-if="datos.paginacion.siguiente" :href="datos.paginacion.siguiente" preserve-scroll class="btn-ghost text-sm">Siguiente →</Link>
                </div>
            </template>
        </div>

        <!-- Nueva tarea / Registrar actividad -->
        <div v-if="formulario" @click.self="formulario = null" class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
            <form @submit.prevent="enviar" class="card p-5 max-w-xl w-full max-h-[90vh] overflow-y-auto space-y-3" role="dialog" aria-modal="true">
                <div class="flex justify-between gap-3">
                    <div>
                        <h3 class="text-lg font-bold">{{ formulario === 'tarea' ? 'Nueva tarea' : 'Registrar actividad' }}</h3>
                        <p v-if="formulario === 'actividad'" class="text-xs text-surface-500">Lo que hizo aunque no se lo hayan asignado. Queda como actividad registrada por usted.</p>
                    </div>
                    <button type="button" @click="formulario = null" class="btn-ghost p-1 h-fit" aria-label="Cerrar"><X class="h-5 w-5"/></button>
                </div>
                <div v-if="$page.props.flash?.error" class="p-2 rounded bg-red-500/15 text-red-700 text-sm">{{ $page.props.flash.error }}</div>

                <div>
                    <label class="text-xs font-semibold">{{ formulario === 'tarea' ? 'Nombre' : 'Actividad' }}</label>
                    <input v-model="nuevo.titulo" class="input w-full" maxlength="160" required :placeholder="formulario === 'tarea' ? 'Ej.: Fotos del coche 3 en 1' : 'Ej.: Edité 3 reels del contenedor de noviembre'"/>
                    <p v-if="errores.titulo" class="text-xs text-red-600">{{ errores.titulo }}</p>
                </div>
                <div>
                    <label class="text-xs font-semibold">Detalle</label>
                    <textarea v-model="nuevo.detalle" rows="3" class="input w-full" :placeholder="formulario === 'tarea' ? 'Instrucciones, contexto y resultado esperado' : 'Explicación corta del trabajo'"></textarea>
                </div>
                <div class="grid sm:grid-cols-2 gap-2">
                    <div v-if="formulario === 'tarea'">
                        <label class="text-xs font-semibold">Responsable</label>
                        <select v-model="nuevo.responsable_id" class="input w-full"><option v-for="u in equipo" :key="u.id" :value="u.id">{{ u.nombre }}</option></select>
                        <p v-if="errores.responsable_id" class="text-xs text-red-600">{{ errores.responsable_id }}</p>
                    </div>
                    <div v-else>
                        <label class="text-xs font-semibold">Área o proceso</label>
                        <select v-model="nuevo.area" class="input w-full"><option v-for="(l, k) in catalogos.areas" :key="k" :value="k">{{ l }}</option></select>
                    </div>
                    <div>
                        <label class="text-xs font-semibold">{{ formulario === 'tarea' ? 'Fecha de entrega' : 'Fecha' }}</label>
                        <input type="date" v-model="nuevo.fecha" class="input w-full" :required="formulario === 'tarea'"
                               :max="formulario === 'actividad' ? hoy() : null" :min="formulario === 'actividad' ? minFechaActividad : null"/>
                        <p v-if="errores.fecha" class="text-xs text-red-600">{{ errores.fecha }}</p>
                    </div>
                    <div v-if="formulario === 'tarea'">
                        <label class="text-xs font-semibold">Prioridad</label>
                        <select v-model="nuevo.prioridad" class="input w-full"><option v-for="(l, k) in catalogos.prioridades" :key="k" :value="k">{{ l }}</option></select>
                    </div>
                    <div v-else>
                        <label class="text-xs font-semibold">Estado</label>
                        <select v-model="nuevo.estado" class="input w-full"><option v-for="(l, k) in catalogos.estados_actividad" :key="k" :value="k">{{ l }}</option></select>
                    </div>
                    <div>
                        <label class="text-xs font-semibold">Unidad de negocio</label>
                        <select v-model="nuevo.unidad" class="input w-full"><option v-for="(l, k) in catalogos.unidades" :key="k" :value="k">{{ l }}</option></select>
                    </div>
                </div>
                <div>
                    <label class="text-xs font-semibold">Relacionado con</label>
                    <SelectorRelacionado :tipos="catalogos.relacionables" v-model:tipo="nuevo.relacionado_tipo" v-model:id="nuevo.relacionado_id"/>
                    <p v-if="errores.relacionado_id" class="text-xs text-red-600">{{ errores.relacionado_id }}</p>
                </div>
                <label v-if="formulario === 'tarea'" class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="nuevo.requiere_aprobacion"/> Requiere aprobación antes de finalizar</label>
                <div>
                    <label class="text-xs font-semibold">{{ formulario === 'tarea' ? 'Archivos de apoyo' : 'Evidencia' }} (opcional)</label>
                    <div class="grid sm:grid-cols-2 gap-2 items-center">
                        <input ref="archivos" type="file" multiple class="text-sm"/>
                        <input v-model="nuevo.enlace" class="input w-full" placeholder="o un enlace (Drive, Canva…)"/>
                    </div>
                    <p v-for="(m, k) in Object.fromEntries(Object.entries(errores).filter(([k]) => k.startsWith('archivos') || k === 'enlace'))" :key="k" class="text-xs text-red-600">{{ m }}</p>
                </div>
                <div class="flex gap-2 pt-1">
                    <button type="submit" :disabled="enviando" class="btn-primary text-sm disabled:opacity-50">{{ enviando ? 'Guardando…' : (formulario === 'tarea' ? 'Asignar tarea' : 'Registrar') }}</button>
                    <button type="button" @click="formulario = null" class="btn-ghost text-sm">Cancelar</button>
                </div>
            </form>
        </div>

        <VentanaTarea v-if="abierta" :t="abierta" :equipo="equipo" :catalogos="catalogos" :dirige="dirige" @cerrar="cerrar"/>
    </AppLayout>
</template>
