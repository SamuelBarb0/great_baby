<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { FileText, Plus, Download } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';

/**
 * Informe mensual de Marketing (3-dic-2026, «Requerimientos Marketing V5», 6):
 * un informe por mes. Se abre el del mes, se cargan los datos y se saca el PDF.
 */
const props = defineProps({
    informes: { type: Array, required: true },
    sugerido: { type: String, required: true },
});

const periodo = ref(props.sugerido);
const abriendo = ref(false);
const abrir = () => {
    if (!periodo.value) return;
    abriendo.value = true;
    router.post('/app/marketing/informes', { periodo: periodo.value }, { onFinish: () => { abriendo.value = false; } });
};
</script>

<template>
    <Head title="Informe mensual"/>
    <AppLayout>
        <div class="space-y-4 max-w-4xl mx-auto">
            <div>
                <h1 class="text-2xl font-bold flex items-center gap-2"><FileText class="h-6 w-6 text-brand-600"/>Informe mensual</h1>
                <p class="text-sm text-surface-500 mt-1">Cargue los datos del mes, revise los textos y saque el PDF del informe de gestión.</p>
            </div>

            <div v-if="$page.props.flash?.error" class="p-3 rounded-lg bg-red-500/15 text-red-700 text-sm">{{ $page.props.flash.error }}</div>

            <form @submit.prevent="abrir" class="card p-4 flex flex-wrap items-end gap-3">
                <div>
                    <label for="periodo" class="text-xs font-semibold">Mes del informe</label>
                    <input id="periodo" type="month" v-model="periodo" class="input" required/>
                </div>
                <button type="submit" :disabled="abriendo" class="btn-primary text-sm disabled:opacity-50"><Plus class="h-4 w-4"/>Abrir informe</button>
                <p class="text-xs text-surface-500 basis-full">Si el mes ya tiene informe, se abre el mismo; si no, se crea con las ventas y pedidos que trae el ERP.</p>
            </form>

            <section class="card divide-y divide-surface-100 dark:divide-surface-800" aria-label="Informes">
                <div v-for="i in informes" :key="i.id" class="p-3 flex flex-wrap items-center justify-between gap-3">
                    <Link :href="`/app/marketing/informes/${i.id}`" class="min-w-0 hover:text-brand-600">
                        <div class="font-semibold">{{ i.periodo_label }}</div>
                        <div class="text-xs text-surface-500">
                            {{ i.publicaciones }} publicaciones · {{ i.campanas }} campañas · actualizado {{ i.actualizado }}
                            <template v-if="i.generado_en"> · PDF generado {{ i.generado_en }}</template>
                        </div>
                    </Link>
                    <div class="flex gap-2">
                        <Link :href="`/app/marketing/informes/${i.id}`" class="btn-ghost border border-brand-300 text-sm">Editar</Link>
                        <a :href="`/app/marketing/informes/${i.id}/pdf`" class="btn-ghost border border-surface-300 dark:border-surface-700 text-sm"><Download class="h-4 w-4"/>PDF</a>
                    </div>
                </div>
                <p v-if="!informes.length" class="p-6 text-center text-sm text-surface-500">Todavía no hay informes. Elija el mes y ábralo.</p>
            </section>
        </div>
    </AppLayout>
</template>
