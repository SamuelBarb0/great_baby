<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { X, MessageSquare, Paperclip, Link2, ExternalLink, Download, ArrowRight, ListChecks, ClipboardList, Lock } from 'lucide-vue-next';
import SelectorRelacionado from '../Tareas/SelectorRelacionado.vue';

/**
 * La ventana de una solicitud: sus datos, la respuesta del área que la atiende,
 * las características por referencia (lo que ve Marketing en la ficha), la
 * tarea que genera, los adjuntos y el historial.
 */
const props = defineProps({
    s: { type: Object, required: true },
    miembros: { type: Object, required: true },
    catalogos: { type: Object, required: true },
    puedeCrearTarea: Boolean,
    equipoTareas: { type: Array, default: () => [] },
});
const emit = defineEmits(['cerrar']);

const opciones = { preserveScroll: true, preserveState: true };
const errores = ref({});
const conErrores = (despues = () => {}) => ({ ...opciones, onError: (e) => { errores.value = e; }, onSuccess: () => { errores.value = {}; despues(); } });
const url = (accion) => `/app/solicitudes/${props.s.id}/${accion}`;

const abierta = computed(() => !['finalizada', 'rechazada'].includes(props.s.estado));

// ─── estados ───
// El que pide motivo o respuesta abre un cuadro antes de enviarse.
const cambio = reactive({ estado: null, texto: '' });
watch(() => props.s.estado, () => { cambio.estado = null; cambio.texto = ''; });
const pideTexto = (e) => e === 'finalizada' || props.catalogos.con_motivo.includes(e);
const destinos = computed(() => {
    const e = props.s.estado;
    if (!props.s.puede_atender) return [];
    if (!abierta.value) return [['en_proceso', 'Reabrir']];
    const d = [];
    if (e === 'pendiente') d.push(['aceptada', 'Aceptar']);
    if (e !== 'en_proceso') d.push(['en_proceso', e === 'pendiente' || e === 'aceptada' ? 'Empezar' : 'Retomar']);
    d.push(['finalizada', 'Finalizar con respuesta']);
    if (e !== 'requiere_info') d.push(['requiere_info', 'Pedir información']);
    if (e !== 'retenida') d.push(['retenida', 'Retener']);
    d.push(['rechazada', 'Rechazar']);
    return d;
});
const mover = (estado) => {
    if (pideTexto(estado) && cambio.estado !== estado) { cambio.estado = estado; cambio.texto = ''; return; }
    const extra = estado === 'finalizada' ? { respuesta: cambio.texto } : (pideTexto(estado) ? { motivo: cambio.texto } : {});
    router.post(url('mover'), { estado, ...extra }, opciones);
};
const PREGUNTA = {
    finalizada: 'Respuesta o lo que se entregó',
    requiere_info: '¿Qué información o documento hace falta?',
    retenida: '¿Qué la está reteniendo?',
    rechazada: '¿Por qué no se puede atender?',
};

// ─── responsable ───
const responsable = ref(props.s.responsable?.id ?? null);
watch(() => props.s.responsable, (r) => { responsable.value = r?.id ?? null; });
const asignar = () => router.post(url('asignar'), { responsable_id: responsable.value }, opciones);

// ─── características por referencia ───
const carac = reactive({ tipo: 'producto', producto_id: null, categoria: 'caracteristicas', texto: '' });
const registrar = () => router.post(url('caracteristica'), { producto_id: carac.producto_id, categoria: carac.categoria, texto: carac.texto },
    conErrores(() => { carac.texto = ''; }));

// ─── tarea ───
const tarea = reactive({ activo: false, responsable_id: props.equipoTareas[0]?.id ?? null, fecha: props.s.fecha_requerida ?? '' });
const crearTarea = () => router.post(url('tarea'), { responsable_id: tarea.responsable_id, fecha: tarea.fecha },
    conErrores(() => { tarea.activo = false; }));

// ─── comentarios y adjuntos ───
const comentario = ref('');
const comentar = () => router.post(url('comentario'), { cuerpo: comentario.value }, { ...opciones, onSuccess: () => { comentario.value = ''; } });
const archivos = ref(null);
const enlace = ref('');
const subiendo = ref(false);
const adjuntar = () => {
    const files = archivos.value?.files ? Array.from(archivos.value.files) : [];
    if (!files.length && !enlace.value.trim()) return;
    subiendo.value = true;
    router.post(url('adjunto'), { archivos: files, enlace: enlace.value || null }, {
        ...conErrores(() => { enlace.value = ''; if (archivos.value) archivos.value.value = ''; }), forceFormData: true,
        onFinish: () => { subiendo.value = false; },
    });
};
const peso = (b) => b ? (b > 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`) : '';

const ICONO = { comentario: '💬', estado: '↦', asignacion: '👤', adjunto: '📎', caracteristica: '🏷️', tarea: '📋' };
const COLOR_ESTADO = {
    pendiente: 'bg-sky-600', aceptada: 'bg-emerald-600', en_proceso: 'bg-amber-500', requiere_info: 'bg-violet-600',
    finalizada: 'bg-emerald-700', rechazada: 'bg-surface-500', retenida: 'bg-red-600',
};
</script>

<template>
    <div @click.self="emit('cerrar')" class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
        <div class="card p-5 max-w-2xl w-full max-h-[90vh] overflow-y-auto space-y-4" role="dialog" aria-modal="true" :aria-label="s.asunto">
            <div class="flex justify-between gap-3">
                <div class="min-w-0">
                    <div class="text-xs text-surface-500 flex flex-wrap items-center gap-1">
                        <b>{{ s.numero }}</b> · {{ s.de }} <ArrowRight class="h-3 w-3"/> {{ s.para }} · pidió {{ s.creador }} el {{ s.creada_en }}
                    </div>
                    <h3 class="text-lg font-bold leading-tight">{{ s.asunto }}</h3>
                    <span class="inline-block mt-1 text-xs text-white px-2 py-0.5 rounded-full" :class="COLOR_ESTADO[s.estado]">{{ s.estado_label }}</span>
                    <span v-if="s.vencida" class="ml-2 text-xs font-semibold text-red-600">Vencida</span>
                </div>
                <button @click="emit('cerrar')" class="btn-ghost p-1 h-fit" aria-label="Cerrar"><X class="h-5 w-5"/></button>
            </div>

            <div v-if="$page.props.flash?.error" class="p-3 rounded-lg bg-red-500/15 border-l-4 border-red-500 text-red-700 text-sm">{{ $page.props.flash.error }}</div>
            <div v-else-if="$page.props.flash?.success" class="p-3 rounded-lg bg-emerald-500/15 border-l-4 border-emerald-500 text-emerald-700 text-sm">{{ $page.props.flash.success }}</div>

            <!-- Datos -->
            <div class="space-y-3 text-sm">
                <div v-if="s.descripcion" class="whitespace-pre-line">{{ s.descripcion }}</div>
                <div class="grid sm:grid-cols-2 gap-x-4 gap-y-2">
                    <div><div class="text-xs font-semibold text-surface-500">Se necesita para</div><span :class="s.vencida ? 'text-red-600 font-semibold' : ''">{{ s.fecha_requerida || '—' }}</span></div>
                    <div><div class="text-xs font-semibold text-surface-500">Prioridad · unidad</div>{{ catalogos.prioridades[s.prioridad] }} · {{ s.unidad_label }}</div>
                    <div v-if="s.relacionado"><div class="text-xs font-semibold text-surface-500">Relacionada con</div>
                        <Link :href="s.relacionado.url" class="text-brand-600 hover:underline inline-flex items-center gap-1"><Link2 class="h-3 w-3"/>{{ s.relacionado.etiqueta }}</Link>
                    </div>
                    <div v-if="s.tarea"><div class="text-xs font-semibold text-surface-500">Tarea</div>
                        <Link :href="s.tarea.url" class="text-brand-600 hover:underline inline-flex items-center gap-1"><ClipboardList class="h-3 w-3"/>#{{ s.tarea.id }} · {{ s.tarea.titulo }}</Link>
                    </div>
                    <div>
                        <div class="text-xs font-semibold text-surface-500">Responsable</div>
                        <div v-if="s.puede_atender && abierta" class="flex gap-2">
                            <select v-model="responsable" class="input py-1 text-sm flex-1">
                                <option :value="null" disabled>Sin asignar</option>
                                <option v-for="u in miembros[s.area_responsable] ?? []" :key="u.id" :value="u.id">{{ u.nombre }}</option>
                            </select>
                            <button v-if="responsable && responsable !== s.responsable?.id" @click="asignar" class="btn-ghost border border-brand-300 text-xs">Asignar</button>
                        </div>
                        <span v-else>{{ s.responsable?.nombre ?? 'Sin asignar' }}</span>
                    </div>
                </div>
            </div>

            <div v-if="s.motivo" class="p-3 rounded-lg bg-violet-500/10 border-l-4 border-violet-500 text-sm">
                <div class="font-semibold text-violet-700">{{ s.estado_label }}</div>{{ s.motivo }}
            </div>
            <div v-if="s.respuesta" class="p-3 rounded-lg bg-emerald-500/10 border-l-4 border-emerald-500 text-sm">
                <div class="font-semibold text-emerald-700">Respuesta</div><div class="whitespace-pre-line">{{ s.respuesta }}</div>
            </div>

            <!-- Movimientos -->
            <div class="flex flex-wrap gap-2">
                <button v-for="([estado, texto], i) in destinos" :key="estado" @click="mover(estado)"
                        :class="i === 0 ? 'btn-primary text-sm' : 'btn-ghost border border-surface-300 dark:border-surface-700 text-sm'">{{ texto }}</button>
                <span v-if="!s.puede_atender && abierta" class="text-sm text-surface-500 flex items-center gap-1"><Lock class="h-4 w-4"/>La atiende {{ s.para }}</span>
                <button v-if="puedeCrearTarea && !s.tarea && !tarea.activo" @click="tarea.activo = true" class="btn-ghost border border-brand-300 text-sm"><ClipboardList class="h-4 w-4"/>Crear tarea</button>
            </div>

            <div v-if="cambio.estado" class="p-3 rounded-lg border border-surface-300 dark:border-surface-700 space-y-2">
                <label class="text-xs font-semibold">{{ PREGUNTA[cambio.estado] }}</label>
                <textarea v-model="cambio.texto" rows="3" class="input w-full"></textarea>
                <div class="flex gap-2">
                    <button @click="mover(cambio.estado)" :disabled="!cambio.texto.trim()" class="btn-primary text-sm disabled:opacity-50">Guardar «{{ catalogos.estados[cambio.estado] }}»</button>
                    <button @click="cambio.estado = null" class="btn-ghost text-sm">Cancelar</button>
                </div>
            </div>

            <div v-if="tarea.activo" class="p-3 rounded-lg border border-brand-300 space-y-2">
                <div class="text-sm font-semibold">Crear tarea con esta solicitud</div>
                <div class="grid sm:grid-cols-2 gap-2">
                    <div>
                        <label class="text-xs font-semibold">Responsable</label>
                        <select v-model="tarea.responsable_id" class="input w-full"><option v-for="u in equipoTareas" :key="u.id" :value="u.id">{{ u.nombre }}</option></select>
                    </div>
                    <div><label class="text-xs font-semibold">Fecha de entrega</label><input type="date" v-model="tarea.fecha" class="input w-full"/></div>
                </div>
                <ul v-if="errores.fecha || errores.responsable_id" class="text-xs text-red-600"><li>{{ errores.fecha || errores.responsable_id }}</li></ul>
                <div class="flex gap-2">
                    <button @click="crearTarea" :disabled="!tarea.responsable_id || !tarea.fecha" class="btn-primary text-sm disabled:opacity-50">Crear tarea</button>
                    <button @click="tarea.activo = false" class="btn-ghost text-sm">Cancelar</button>
                </div>
            </div>

            <!-- Características por referencia -->
            <div v-if="s.caracteristicas.length || (s.puede_atender && s.es_contenedor)" class="space-y-2">
                <div class="text-sm font-semibold flex items-center gap-1"><ListChecks class="h-4 w-4"/>Características por referencia</div>
                <p class="text-xs text-surface-500">Lo que se registre aquí le aparece a Marketing en la ficha del producto.</p>
                <ul v-if="s.caracteristicas.length" class="space-y-1.5 text-sm">
                    <li v-for="c in s.caracteristicas" :key="c.id" class="border-l-2 border-brand-300 pl-2">
                        <div class="text-xs text-surface-500"><b>{{ c.producto }}</b> · {{ c.categoria_label }}</div>
                        <div class="whitespace-pre-line">{{ c.texto }}</div>
                        <div class="text-xs text-surface-400">{{ c.autor }} · {{ c.en }}</div>
                    </li>
                </ul>
                <div v-if="s.puede_atender" class="p-3 rounded-lg border border-surface-200 dark:border-surface-700 space-y-2">
                    <div>
                        <label class="text-xs font-semibold">Referencia</label>
                        <SelectorRelacionado :tipos="{ producto: 'Producto' }" url="/app/solicitudes/relacionables" v-model:tipo="carac.tipo" v-model:id="carac.producto_id"/>
                    </div>
                    <div class="grid sm:grid-cols-[auto_1fr] gap-2">
                        <select v-model="carac.categoria" class="input"><option v-for="(l, k) in catalogos.categorias" :key="k" :value="k">{{ l }}</option></select>
                        <textarea v-model="carac.texto" rows="2" class="input w-full" placeholder="Ej.: Estructura en aluminio, plegable con una mano, incluye mosquitero"></textarea>
                    </div>
                    <ul v-if="errores.producto_id || errores.texto" class="text-xs text-red-600"><li>{{ errores.producto_id || errores.texto }}</li></ul>
                    <button @click="registrar" :disabled="!carac.producto_id || !carac.texto.trim()" class="btn-ghost border border-brand-300 text-sm disabled:opacity-50">Registrar característica</button>
                </div>
            </div>

            <!-- Adjuntos -->
            <div class="space-y-2">
                <div class="text-sm font-semibold flex items-center gap-1"><Paperclip class="h-4 w-4"/>Archivos y enlaces</div>
                <ul v-if="s.adjuntos_lista.length" class="space-y-1 text-sm">
                    <li v-for="a in s.adjuntos_lista" :key="a.id" class="flex items-center justify-between gap-2">
                        <a :href="`/app/solicitudes/adjunto/${a.id}`" target="_blank" rel="noopener" class="text-brand-600 hover:underline truncate inline-flex items-center gap-1">
                            <ExternalLink v-if="a.es_enlace" class="h-3 w-3 shrink-0"/>{{ a.nombre }}
                        </a>
                        <span class="text-xs text-surface-400 shrink-0 flex items-center gap-2">
                            {{ peso(a.tamano) }} · {{ a.autor }}
                            <a v-if="!a.es_enlace" :href="`/app/solicitudes/adjunto/${a.id}?descargar=1`" class="hover:text-brand-600" aria-label="Descargar"><Download class="h-3.5 w-3.5"/></a>
                        </span>
                    </li>
                </ul>
                <div class="grid sm:grid-cols-[1fr_1fr_auto] gap-2 items-center">
                    <input ref="archivos" type="file" multiple class="text-sm"/>
                    <input v-model="enlace" class="input w-full" placeholder="o pegue un enlace (Drive, Canva…)"/>
                    <button @click="adjuntar" :disabled="subiendo" class="btn-ghost border border-brand-300 text-sm disabled:opacity-50">{{ subiendo ? 'Subiendo…' : 'Adjuntar' }}</button>
                </div>
                <p v-for="(m, k) in Object.fromEntries(Object.entries(errores).filter(([k]) => k.startsWith('archivos') || k === 'enlace'))" :key="k" class="text-xs text-red-600">{{ m }}</p>
            </div>

            <!-- Comentarios e historial -->
            <div class="space-y-2">
                <div class="text-sm font-semibold flex items-center gap-1"><MessageSquare class="h-4 w-4"/>Comentarios e historial</div>
                <div class="flex gap-2">
                    <input v-model="comentario" @keydown.enter="comentario.trim() && comentar()" class="input w-full" placeholder="Escriba un comentario…"/>
                    <button @click="comentar" :disabled="!comentario.trim()" class="btn-primary text-sm disabled:opacity-50">Enviar</button>
                </div>
                <ul class="space-y-1.5 text-sm">
                    <li v-for="c in s.comentarios" :key="c.id" class="border-l-2 pl-2" :class="c.tipo === 'comentario' ? 'border-brand-300' : 'border-surface-200 text-surface-500'">
                        <span class="mr-1">{{ ICONO[c.tipo] }}</span>{{ c.cuerpo }}
                        <div class="text-xs text-surface-400">{{ c.autor }} · {{ c.en }}</div>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</template>
