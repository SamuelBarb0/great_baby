<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Rocket, Plus, AlertTriangle, Clock, CheckCircle2, CalendarDays, User } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';

/**
 * Tablero de lanzamiento · un tablero por contenedor, con su avance (tarjetas
 * finalizadas de 10). Los contenedores que existían antes del tablero se
 * pueden sumar con «Crear lanzamiento».
 */
const props = defineProps({
    contenedores: { type: Array, required: true },
    pendientes: { type: Array, default: () => [] },
});

const crear = (c) => router.post('/app/marketing/lanzamientos', { importacion_id: c.importacion_id });

// ─── pendientes: vencido, bloqueado, por aprobar y por vencer ───
const MOTIVOS = {
    vencida: { label: 'Vencidas', una: 'Vencida', color: 'bg-red-600', texto: 'text-red-700' },
    bloqueada: { label: 'Bloqueadas', una: 'Bloqueada', color: 'bg-red-500', texto: 'text-red-700' },
    por_aprobar: { label: 'Por aprobar', una: 'Por aprobar', color: 'bg-violet-600', texto: 'text-violet-700' },
    por_vencer: { label: 'Vencen en 3 días', una: 'Por vencer', color: 'bg-amber-500', texto: 'text-amber-700' },
};
const motivo = ref(null);
const soloMias = ref(false);
const conteo = computed(() => Object.fromEntries(Object.keys(MOTIVOS).map((m) => [m, props.pendientes.filter((p) => p.motivo === m).length])));
const visibles = computed(() => props.pendientes.filter((p) => (!motivo.value || p.motivo === motivo.value) && (!soloMias.value || p.mia)));
</script>

<template>
    <Head title="Lanzamientos"/>
    <AppLayout>
        <div class="space-y-4">
            <div>
                <h1 class="text-2xl font-bold flex items-center gap-2"><Rocket class="h-6 w-6 text-brand-600"/>Lanzamientos</h1>
                <p class="text-sm text-surface-500 mt-1">Un tablero por contenedor, desde su llegada hasta el lanzamiento de sus productos.</p>
            </div>

            <div v-if="$page.props.flash?.success" class="p-3 rounded-lg bg-emerald-500/15 border-l-4 border-emerald-500 text-emerald-700 text-sm">{{ $page.props.flash.success }}</div>
            <div v-if="$page.props.flash?.error" class="p-3 rounded-lg bg-red-500/15 border-l-4 border-red-500 text-red-700 text-sm">{{ $page.props.flash.error }}</div>

            <section v-if="pendientes.length" class="card p-3 space-y-2" aria-label="Pendientes">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="font-semibold">Lo que pide atención</h2>
                    <label class="text-xs flex items-center gap-1.5"><input type="checkbox" v-model="soloMias"/> Solo las que puedo trabajar</label>
                </div>
                <div class="flex flex-wrap gap-2 text-xs">
                    <button type="button" @click="motivo = null" :class="['px-2.5 py-1 rounded-full border', !motivo ? 'bg-surface-800 text-white border-surface-800' : 'border-surface-300 dark:border-surface-700']">Todas · {{ pendientes.length }}</button>
                    <template v-for="(m, k) in MOTIVOS" :key="k">
                        <button v-if="conteo[k]" type="button" @click="motivo = k"
                                :class="['px-2.5 py-1 rounded-full border', motivo === k ? `${m.color} text-white border-transparent` : 'border-surface-300 dark:border-surface-700']">{{ m.label }} · {{ conteo[k] }}</button>
                    </template>
                </div>
                <ul class="divide-y divide-surface-100 dark:divide-surface-800 max-h-96 overflow-y-auto">
                    <li v-for="p in visibles" :key="p.id">
                        <Link :href="p.url" class="py-2 flex flex-wrap items-center justify-between gap-2 text-sm hover:text-brand-600">
                            <span class="min-w-0">
                                <span class="font-semibold">{{ p.titulo }}</span>
                                <span class="text-surface-500"> · {{ p.contenedor }}</span>
                                <span v-if="p.bloqueo" class="block text-xs text-red-700 truncate">{{ p.bloqueo }}</span>
                            </span>
                            <span class="flex items-center gap-3 text-xs shrink-0">
                                <span v-if="p.responsable" class="text-surface-500 flex items-center gap-1"><User class="h-3 w-3"/>{{ p.responsable }}</span>
                                <span v-if="p.vence_en" class="flex items-center gap-1" :class="p.motivo === 'vencida' ? 'text-red-600 font-semibold' : 'text-surface-500'"><CalendarDays class="h-3 w-3"/>{{ p.vence_en }}</span>
                                <span class="font-semibold" :class="MOTIVOS[p.motivo].texto">{{ MOTIVOS[p.motivo].una }}</span>
                            </span>
                        </Link>
                    </li>
                    <li v-if="!visibles.length" class="py-3 text-xs text-surface-500">Nada con ese filtro.</li>
                </ul>
            </section>

            <div v-if="!contenedores.length" class="card p-6 text-center text-surface-500">
                Todavía no hay contenedores. Cuando Compras cree uno, su tablero aparece aquí.
            </div>

            <div v-else class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3">
                <div v-for="c in contenedores" :key="c.importacion_id" class="card p-4 space-y-3">
                    <div>
                        <div class="font-bold">{{ c.numero }}</div>
                        <div class="text-sm text-surface-500">
                            {{ c.contenedor || 'Sin número de contenedor' }}<span v-if="c.eta"> · ETA {{ c.eta }}</span>
                        </div>
                    </div>

                    <template v-if="c.lanzamiento">
                        <div>
                            <div class="flex justify-between text-xs text-surface-500 mb-1">
                                <span><b class="text-surface-800 dark:text-surface-200">{{ c.lanzamiento.avance.porcentaje }}%</b> · {{ c.lanzamiento.finalizadas }} de {{ c.lanzamiento.total }} tarjetas</span>
                                <span v-if="c.lanzamiento.finalizado_en" class="text-emerald-700 font-semibold flex items-center gap-1">
                                    <CheckCircle2 class="h-3.5 w-3.5"/>Lanzado {{ c.lanzamiento.finalizado_en }}
                                </span>
                            </div>
                            <div class="h-2 rounded-full bg-surface-200 overflow-hidden">
                                <div class="h-full bg-emerald-500" :style="{ width: c.lanzamiento.avance.porcentaje + '%' }"></div>
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-2 text-xs">
                            <span v-if="c.lanzamiento.bloqueadas" class="px-2 py-0.5 rounded-full bg-red-500/15 text-red-700 flex items-center gap-1">
                                <AlertTriangle class="h-3 w-3"/>{{ c.lanzamiento.bloqueadas }} bloqueada(s)
                            </span>
                            <span v-if="c.lanzamiento.por_aprobar" class="px-2 py-0.5 rounded-full bg-violet-500/15 text-violet-700 flex items-center gap-1">
                                <Clock class="h-3 w-3"/>{{ c.lanzamiento.por_aprobar }} por aprobar
                            </span>
                        </div>
                        <Link :href="`/app/marketing/lanzamientos/${c.lanzamiento.id}`" class="btn-primary w-full justify-center text-sm">Abrir tablero</Link>
                    </template>

                    <button v-else @click="crear(c)" class="btn-ghost border border-brand-300 w-full justify-center text-sm">
                        <Plus class="h-4 w-4"/>Crear lanzamiento
                    </button>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
