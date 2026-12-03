<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { X, AlertTriangle, Check, MessageSquare, Paperclip, Lock, Link2, ExternalLink, Download } from 'lucide-vue-next';
import SelectorRelacionado from './SelectorRelacionado.vue';

/**
 * La ventana de una tarea o actividad: sus datos, los cambios de estado, la
 * aprobación, los comentarios con el historial y los adjuntos. Cada acción va
 * al servidor y vuelve a esta misma ventana ya actualizada.
 */
const props = defineProps({
    t: { type: Object, required: true },
    equipo: { type: Array, required: true },
    catalogos: { type: Object, required: true },
    dirige: Boolean,
});
const emit = defineEmits(['cerrar']);

const opciones = { preserveScroll: true, preserveState: true };
const errores = ref({});
const conErrores = { ...opciones, onError: (e) => { errores.value = e; }, onSuccess: () => { errores.value = {}; } };

const esActividad = computed(() => props.t.tipo === 'actividad');
const estados = computed(() => esActividad.value ? props.catalogos.estados_actividad : props.catalogos.estados_tarea);

// ─── datos editables ───
const datos = reactive({});
const cargar = () => Object.assign(datos, {
    titulo: props.t.titulo,
    detalle: props.t.detalle ?? '',
    responsable_id: props.t.responsable?.id ?? null,
    unidad: props.t.unidad,
    area: props.t.area,
    prioridad: props.t.prioridad,
    fecha: props.t.fecha ?? '',
    requiere_aprobacion: props.t.requiere_aprobacion,
    relacionado_tipo: props.t.relacionado_tipo,
    relacionado_id: props.t.relacionado_id,
});
watch(() => props.t, cargar, { immediate: true });
const editando = ref(false);
const guardar = () => {
    const d = { ...datos };
    if (esActividad.value) { delete d.responsable_id; delete d.prioridad; delete d.requiere_aprobacion; }
    else { delete d.area; }
    router.put(`/app/tareas/${props.t.id}`, d, { ...conErrores, onSuccess: () => { errores.value = {}; editando.value = false; } });
};

// ─── estados ───
const mover = (estado, extra = {}) => router.post(`/app/tareas/${props.t.id}/mover`, { estado, ...extra }, opciones);
const bloqueo = reactive({ activo: false, motivo: '', necesita: '' });
const confirmarBloqueo = () => mover('bloqueado', { motivo: bloqueo.motivo, necesita: bloqueo.necesita });
watch(() => props.t.estado, () => { bloqueo.activo = false; devolucion.activo = false; });

/** A dónde puede ir desde donde está, con el texto del botón. */
const destinos = computed(() => {
    const t = props.t;
    if (!t.puede_trabajar) return [];
    if (esActividad.value) {
        return Object.entries(props.catalogos.estados_actividad).filter(([k]) => k !== t.estado).map(([k, v]) => [k, `Marcar «${v}»`]);
    }
    const d = [];
    if (t.estado === 'por_hacer') d.push(['en_proceso', 'Empezar']);
    if (t.estado === 'bloqueado') d.push(['en_proceso', 'Retomar']);
    if (t.estado === 'en_proceso') {
        // Si requiere aprobación, el responsable la envía; quien dirige puede finalizarla.
        if (t.requiere_aprobacion && !props.dirige) d.push(['pendiente_aprobacion', 'Enviar a aprobación']);
        else d.push(['finalizado', 'Finalizar']);
        // Sin aprobación obligatoria también se puede pedir revisión.
        if (!t.requiere_aprobacion && !props.dirige) d.push(['pendiente_aprobacion', 'Pedir revisión']);
    }
    if (t.estado === 'finalizado' && props.dirige) d.push(['en_proceso', 'Reabrir']);
    return d;
});
const puedeBloquear = computed(() => !esActividad.value && props.t.puede_trabajar && ['por_hacer', 'en_proceso'].includes(props.t.estado));

const aprobar = () => router.post(`/app/tareas/${props.t.id}/aprobar`, {}, opciones);
const devolucion = reactive({ activo: false, observaciones: '' });
const devolver = () => router.post(`/app/tareas/${props.t.id}/devolver`, { observaciones: devolucion.observaciones }, {
    ...opciones, onSuccess: () => { devolucion.activo = false; devolucion.observaciones = ''; },
});

// ─── comentarios y adjuntos ───
const comentario = ref('');
const comentar = () => router.post(`/app/tareas/${props.t.id}/comentario`, { cuerpo: comentario.value }, {
    ...opciones, onSuccess: () => { comentario.value = ''; },
});
const archivos = ref(null);
const enlace = ref('');
const subiendo = ref(false);
const adjuntar = () => {
    const files = archivos.value?.files ? Array.from(archivos.value.files) : [];
    if (!files.length && !enlace.value.trim()) return;
    subiendo.value = true;
    router.post(`/app/tareas/${props.t.id}/adjunto`, { archivos: files, enlace: enlace.value || null }, {
        ...conErrores, forceFormData: true,
        onSuccess: () => { enlace.value = ''; if (archivos.value) archivos.value.value = ''; errores.value = {}; },
        onFinish: () => { subiendo.value = false; },
    });
};
const peso = (b) => b ? (b > 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`) : '';

const ICONO = { comentario: '💬', estado: '↦', edicion: '✏️', asignacion: '👤', bloqueo: '⛔', aprobacion: '✅', devolucion: '↩', adjunto: '📎' };
const COLOR_ESTADO = {
    por_hacer: 'bg-emerald-600', en_proceso: 'bg-amber-500', pendiente_aprobacion: 'bg-violet-600',
    bloqueado: 'bg-red-600', finalizado: 'bg-emerald-700', realizada: 'bg-emerald-700', pendiente_continuar: 'bg-sky-600',
};
</script>

<template>
    <div @click.self="emit('cerrar')" class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
        <div class="card p-5 max-w-2xl w-full max-h-[90vh] overflow-y-auto space-y-4" role="dialog" aria-modal="true" :aria-label="t.titulo">
            <div class="flex justify-between gap-3">
                <div class="min-w-0">
                    <div class="text-xs text-surface-500">
                        {{ esActividad ? 'Actividad registrada por ' + (t.responsable?.nombre ?? '') : 'Tarea #' + t.id + ' · asignada por ' + (t.creador ?? '—') }} · {{ t.creada }}
                    </div>
                    <h3 class="text-lg font-bold leading-tight">{{ t.titulo }}</h3>
                    <span class="inline-block mt-1 text-xs text-white px-2 py-0.5 rounded-full" :class="COLOR_ESTADO[t.estado]">{{ t.estado_label }}</span>
                    <span v-if="t.vencida" class="ml-2 text-xs font-semibold text-red-600">Vencida</span>
                </div>
                <button @click="emit('cerrar')" class="btn-ghost p-1 h-fit" aria-label="Cerrar"><X class="h-5 w-5"/></button>
            </div>

            <div v-if="$page.props.flash?.error" class="p-3 rounded-lg bg-red-500/15 border-l-4 border-red-500 text-red-700 text-sm">{{ $page.props.flash.error }}</div>

            <!-- Datos -->
            <div v-if="!editando" class="space-y-3 text-sm">
                <div v-if="t.detalle" class="whitespace-pre-line">{{ t.detalle }}</div>
                <div class="grid sm:grid-cols-2 gap-x-4 gap-y-2">
                    <div v-if="!esActividad"><div class="text-xs font-semibold text-surface-500">Responsable</div>{{ t.responsable?.nombre }}</div>
                    <div><div class="text-xs font-semibold text-surface-500">{{ esActividad ? 'Fecha' : 'Fecha de entrega' }}</div><span :class="t.vencida ? 'text-red-600 font-semibold' : ''">{{ t.fecha || '—' }}</span></div>
                    <div v-if="!esActividad"><div class="text-xs font-semibold text-surface-500">Prioridad</div>{{ catalogos.prioridades[t.prioridad] }}</div>
                    <div v-else><div class="text-xs font-semibold text-surface-500">Área o proceso</div>{{ t.area_label }}</div>
                    <div><div class="text-xs font-semibold text-surface-500">Unidad de negocio</div>{{ t.unidad_label }}</div>
                    <div v-if="t.relacionado"><div class="text-xs font-semibold text-surface-500">Relacionado con</div>
                        <Link :href="t.relacionado.url" class="text-brand-600 hover:underline inline-flex items-center gap-1"><Link2 class="h-3 w-3"/>{{ t.relacionado.etiqueta }}</Link>
                    </div>
                    <div v-if="!esActividad && t.requiere_aprobacion"><div class="text-xs font-semibold text-surface-500">Aprobación</div>Requiere aprobación antes de finalizar</div>
                </div>
                <button v-if="t.puede_editar && !['finalizado'].includes(t.estado)" @click="editando = true" class="btn-ghost border border-brand-300 text-sm">Editar datos</button>
            </div>

            <!-- Edición -->
            <div v-else class="space-y-2">
                <div><label class="text-xs font-semibold">Nombre</label><input v-model="datos.titulo" class="input w-full" maxlength="160"/></div>
                <div><label class="text-xs font-semibold">Detalle</label><textarea v-model="datos.detalle" rows="3" class="input w-full"></textarea></div>
                <div class="grid sm:grid-cols-2 gap-2">
                    <div v-if="!esActividad">
                        <label class="text-xs font-semibold">Responsable</label>
                        <select v-model="datos.responsable_id" class="input w-full">
                            <option v-for="u in equipo" :key="u.id" :value="u.id">{{ u.nombre }}</option>
                        </select>
                    </div>
                    <div v-else>
                        <label class="text-xs font-semibold">Área o proceso</label>
                        <select v-model="datos.area" class="input w-full"><option v-for="(l, k) in catalogos.areas" :key="k" :value="k">{{ l }}</option></select>
                    </div>
                    <div><label class="text-xs font-semibold">{{ esActividad ? 'Fecha' : 'Fecha de entrega' }}</label><input type="date" v-model="datos.fecha" class="input w-full"/></div>
                    <div v-if="!esActividad">
                        <label class="text-xs font-semibold">Prioridad</label>
                        <select v-model="datos.prioridad" class="input w-full"><option v-for="(l, k) in catalogos.prioridades" :key="k" :value="k">{{ l }}</option></select>
                    </div>
                    <div>
                        <label class="text-xs font-semibold">Unidad de negocio</label>
                        <select v-model="datos.unidad" class="input w-full"><option v-for="(l, k) in catalogos.unidades" :key="k" :value="k">{{ l }}</option></select>
                    </div>
                </div>
                <div>
                    <label class="text-xs font-semibold">Relacionado con</label>
                    <SelectorRelacionado :tipos="catalogos.relacionables" v-model:tipo="datos.relacionado_tipo" v-model:id="datos.relacionado_id" :etiqueta="t.relacionado?.etiqueta"/>
                </div>
                <label v-if="!esActividad" class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="datos.requiere_aprobacion"/> Requiere aprobación antes de finalizar</label>
                <ul v-if="Object.keys(errores).length" class="text-xs text-red-600 space-y-0.5"><li v-for="(m, k) in errores" :key="k">{{ m }}</li></ul>
                <div class="flex gap-2">
                    <button @click="guardar" class="btn-primary text-sm">Guardar</button>
                    <button @click="editando = false; cargar()" class="btn-ghost text-sm">Cancelar</button>
                </div>
            </div>

            <div v-if="t.bloqueo" class="p-3 rounded-lg bg-red-500/10 border-l-4 border-red-500 text-sm space-y-1">
                <div class="font-semibold text-red-700 flex items-center gap-1"><AlertTriangle class="h-4 w-4"/>Retenida</div>
                <div><b>Motivo:</b> {{ t.bloqueo.motivo }}</div>
                <div><b>Se necesita para continuar:</b> {{ t.bloqueo.necesita }}</div>
            </div>
            <div v-if="t.aprobada" class="text-sm text-emerald-700">✅ Aprobada por {{ t.aprobada.por }} el {{ t.aprobada.en }}</div>

            <!-- Movimientos -->
            <div class="flex flex-wrap gap-2">
                <button v-for="([estado, texto], i) in destinos" :key="estado" @click="mover(estado)"
                        :class="i === 0 ? 'btn-primary text-sm' : 'btn-ghost border border-surface-300 dark:border-surface-700 text-sm'">{{ texto }}</button>
                <button v-if="puedeBloquear && !bloqueo.activo" @click="bloqueo.activo = true" class="btn-ghost border border-red-300 text-red-700 text-sm">Retener / Bloquear</button>
                <template v-if="t.estado === 'pendiente_aprobacion'">
                    <template v-if="dirige">
                        <button @click="aprobar" class="btn-primary text-sm"><Check class="h-4 w-4"/>Aprobar</button>
                        <button v-if="!devolucion.activo" @click="devolucion.activo = true" class="btn-ghost border border-amber-300 text-amber-700 text-sm">Devolver con observaciones</button>
                    </template>
                    <span v-else class="text-sm text-violet-700 flex items-center gap-1"><Lock class="h-4 w-4"/>Esperando aprobación de {{ t.creador }}</span>
                </template>
                <span v-if="!t.puede_trabajar && !esActividad && t.estado !== 'finalizado'" class="text-sm text-surface-500 flex items-center gap-1">
                    <Lock class="h-4 w-4"/>La trabaja {{ t.responsable?.nombre }}
                </span>
            </div>

            <div v-if="bloqueo.activo" class="p-3 rounded-lg border border-red-300 space-y-2">
                <div class="text-sm font-semibold text-red-700">Retener la tarea</div>
                <div><label class="text-xs font-semibold">Motivo</label><textarea v-model="bloqueo.motivo" rows="2" class="input w-full"></textarea></div>
                <div><label class="text-xs font-semibold">¿Qué se necesita para continuar?</label><textarea v-model="bloqueo.necesita" rows="2" class="input w-full"></textarea></div>
                <div class="flex gap-2">
                    <button @click="confirmarBloqueo" :disabled="!bloqueo.motivo.trim() || !bloqueo.necesita.trim()" class="btn-primary text-sm disabled:opacity-50">Retener</button>
                    <button @click="bloqueo.activo = false" class="btn-ghost text-sm">Cancelar</button>
                </div>
            </div>

            <div v-if="devolucion.activo" class="p-3 rounded-lg border border-amber-300 space-y-2">
                <label class="text-xs font-semibold">¿Qué hay que ajustar?</label>
                <textarea v-model="devolucion.observaciones" rows="2" class="input w-full"></textarea>
                <div class="flex gap-2">
                    <button @click="devolver" :disabled="!devolucion.observaciones.trim()" class="btn-primary text-sm disabled:opacity-50">Devolver a «En proceso»</button>
                    <button @click="devolucion.activo = false" class="btn-ghost text-sm">Cancelar</button>
                </div>
            </div>

            <!-- Adjuntos -->
            <div class="space-y-2">
                <div class="text-sm font-semibold flex items-center gap-1"><Paperclip class="h-4 w-4"/>{{ esActividad ? 'Evidencia y adjuntos' : 'Archivos y enlaces' }}</div>
                <ul v-if="t.adjuntos_lista.length" class="space-y-1 text-sm">
                    <li v-for="a in t.adjuntos_lista" :key="a.id" class="flex items-center justify-between gap-2">
                        <a :href="`/app/tareas/adjunto/${a.id}`" target="_blank" rel="noopener" class="text-brand-600 hover:underline truncate inline-flex items-center gap-1">
                            <ExternalLink v-if="a.es_enlace" class="h-3 w-3 shrink-0"/>{{ a.nombre }}
                        </a>
                        <span class="text-xs text-surface-400 shrink-0 flex items-center gap-2">
                            {{ peso(a.tamano) }} · {{ a.autor }}
                            <a v-if="!a.es_enlace" :href="`/app/tareas/adjunto/${a.id}?descargar=1`" class="hover:text-brand-600" aria-label="Descargar"><Download class="h-3.5 w-3.5"/></a>
                        </span>
                    </li>
                </ul>
                <div class="grid sm:grid-cols-[1fr_1fr_auto] gap-2 items-center">
                    <input ref="archivos" type="file" multiple class="text-sm"/>
                    <input v-model="enlace" class="input w-full" placeholder="o pegue un enlace (Drive, Canva…)"/>
                    <button @click="adjuntar" :disabled="subiendo" class="btn-ghost border border-brand-300 text-sm disabled:opacity-50">{{ subiendo ? 'Subiendo…' : 'Adjuntar' }}</button>
                </div>
                <ul v-if="!editando && Object.keys(errores).length" class="text-xs text-red-600 space-y-0.5"><li v-for="(m, k) in errores" :key="k">{{ m }}</li></ul>
            </div>

            <!-- Comentarios e historial -->
            <div class="space-y-2">
                <div class="text-sm font-semibold flex items-center gap-1"><MessageSquare class="h-4 w-4"/>Comentarios e historial</div>
                <div class="flex gap-2">
                    <input v-model="comentario" @keydown.enter="comentario.trim() && comentar()" class="input w-full" placeholder="Escriba un comentario…"/>
                    <button @click="comentar" :disabled="!comentario.trim()" class="btn-primary text-sm disabled:opacity-50">Enviar</button>
                </div>
                <ul class="space-y-1.5 text-sm">
                    <li v-for="c in t.comentarios" :key="c.id" class="border-l-2 pl-2" :class="c.tipo === 'comentario' ? 'border-brand-300' : 'border-surface-200 text-surface-500'">
                        <span class="mr-1">{{ ICONO[c.tipo] }}</span>{{ c.cuerpo }}
                        <div class="text-xs text-surface-400">{{ c.autor }} · {{ c.en }}</div>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</template>
