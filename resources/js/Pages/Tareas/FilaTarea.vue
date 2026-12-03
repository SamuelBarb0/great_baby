<script setup>
import { CalendarDays, Paperclip, User, Link2, AlertTriangle } from 'lucide-vue-next';

/**
 * Una tarea o actividad en una lista. Se usa en las cuatro vistas de «Tareas»;
 * al hacer clic se abre su ventana.
 */
defineProps({
    t: { type: Object, required: true },
    // Mostrar a quién está asignada (en el seguimiento y el historial).
    conResponsable: { type: Boolean, default: false },
});
defineEmits(['abrir']);

const ESTADO = {
    por_hacer: 'bg-emerald-100 text-emerald-800',
    en_proceso: 'bg-amber-100 text-amber-900',
    pendiente_aprobacion: 'bg-violet-100 text-violet-800',
    bloqueado: 'bg-red-100 text-red-800',
    finalizado: 'bg-surface-100 text-surface-600',
    realizada: 'bg-surface-100 text-surface-600',
    pendiente_continuar: 'bg-sky-100 text-sky-800',
};
const PRIORIDAD = {
    urgente: 'bg-red-600 text-white',
    alta: 'bg-orange-100 text-orange-800 ring-1 ring-orange-300',
};
</script>

<template>
    <button type="button" @click="$emit('abrir', t)"
            class="w-full text-left p-3 flex flex-wrap items-start justify-between gap-x-4 gap-y-1 hover:bg-surface-50 dark:hover:bg-surface-800/50 transition"
            :class="t.vencida ? 'border-l-4 border-red-500' : 'border-l-4 border-transparent'">
        <div class="min-w-0 flex-1 space-y-1">
            <div class="flex flex-wrap items-center gap-2">
                <span v-if="t.tipo === 'actividad'" class="text-[11px] font-semibold uppercase tracking-wide text-sky-700">Actividad registrada</span>
                <span v-if="PRIORIDAD[t.prioridad] && t.tipo === 'tarea'" class="text-[11px] font-bold px-1.5 py-0.5 rounded" :class="PRIORIDAD[t.prioridad]">{{ t.prioridad === 'urgente' ? 'URGENTE' : 'Alta' }}</span>
                <span class="font-semibold leading-tight" :class="['finalizado', 'realizada'].includes(t.estado) ? 'text-surface-500' : ''">{{ t.titulo }}</span>
            </div>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-surface-500">
                <span v-if="conResponsable && t.responsable" class="flex items-center gap-1"><User class="h-3 w-3"/>{{ t.responsable.nombre }}</span>
                <span v-if="t.asignada_por" >Asignó {{ t.asignada_por }}</span>
                <span>{{ t.unidad_label }}</span>
                <span v-if="t.area_label">{{ t.area_label }}</span>
                <span v-if="t.relacionado" class="flex items-center gap-1"><Link2 class="h-3 w-3"/>{{ t.relacionado.etiqueta }}</span>
                <span v-if="t.adjuntos" class="flex items-center gap-1"><Paperclip class="h-3 w-3"/>{{ t.adjuntos }}</span>
            </div>
            <div v-if="t.bloqueo" class="text-xs text-red-700 flex items-start gap-1"><AlertTriangle class="h-3 w-3 mt-0.5 shrink-0"/>{{ t.bloqueo.motivo }} · Se necesita: {{ t.bloqueo.necesita }}</div>
        </div>
        <div class="flex items-center gap-2 shrink-0">
            <span v-if="t.fecha" class="text-xs flex items-center gap-1" :class="t.vencida ? 'text-red-600 font-semibold' : 'text-surface-500'">
                <CalendarDays class="h-3 w-3"/>{{ t.vencida ? 'Venció ' : (t.tipo === 'tarea' ? 'Entrega ' : '') }}{{ t.fecha }}
            </span>
            <span class="text-xs font-semibold px-2 py-0.5 rounded-full whitespace-nowrap" :class="ESTADO[t.estado]">{{ t.estado_label }}</span>
        </div>
    </button>
</template>
