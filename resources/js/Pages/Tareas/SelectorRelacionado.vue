<script setup>
import { ref, watch } from 'vue';
import axios from 'axios';

/**
 * «Relacionado con»: elige el tipo (producto, contenedor, lanzamiento o
 * publicación de la parrilla) y busca el registro. Devuelve tipo e id.
 */
const props = defineProps({
    tipos: { type: Object, required: true },
    tipo: { type: String, default: null },
    id: { type: Number, default: null },
    // Lo que se muestra del registro ya elegido.
    etiqueta: { type: String, default: null },
    // Solicitudes usa su propio buscador (otros tipos y otro permiso).
    url: { type: String, default: '/app/tareas/relacionables' },
});
const emit = defineEmits(['update:tipo', 'update:id']);

const q = ref('');
const resultados = ref([]);
const elegido = ref(props.etiqueta);
const buscando = ref(false);
let reloj = null;

const buscar = () => {
    if (!props.tipo) return;
    clearTimeout(reloj);
    reloj = setTimeout(async () => {
        buscando.value = true;
        try {
            const { data } = await axios.get(props.url, { params: { tipo: props.tipo, q: q.value } });
            resultados.value = data;
        } finally {
            buscando.value = false;
        }
    }, 250);
};

const cambiarTipo = (t) => {
    emit('update:tipo', t || null);
    emit('update:id', null);
    elegido.value = null;
    q.value = '';
    resultados.value = [];
};
watch(() => props.tipo, (t) => { if (t && !props.id) buscar(); });

const elegir = (r) => {
    emit('update:id', r.id);
    elegido.value = r.etiqueta;
    resultados.value = [];
};
const quitar = () => {
    emit('update:id', null);
    elegido.value = null;
    buscar();
};
</script>

<template>
    <div class="space-y-1">
        <div class="grid grid-cols-[auto_1fr] gap-2">
            <select :value="tipo || ''" @change="cambiarTipo($event.target.value)" class="input">
                <option value="">Nada</option>
                <option v-for="(label, k) in tipos" :key="k" :value="k">{{ label }}</option>
            </select>
            <div v-if="tipo && id" class="input flex items-center justify-between gap-2 bg-surface-50 dark:bg-surface-800">
                <span class="truncate">{{ elegido || `#${id}` }}</span>
                <button type="button" @click="quitar" class="text-xs text-brand-600 hover:underline shrink-0">Cambiar</button>
            </div>
            <input v-else-if="tipo" v-model="q" @input="buscar" @focus="buscar" class="input w-full" :placeholder="`Buscar ${tipos[tipo].toLowerCase()}…`"/>
        </div>
        <ul v-if="tipo && !id && resultados.length" class="card max-h-48 overflow-y-auto divide-y divide-surface-100 dark:divide-surface-800 text-sm">
            <li v-for="r in resultados" :key="r.id">
                <button type="button" @click="elegir(r)" class="w-full text-left px-3 py-1.5 hover:bg-surface-50 dark:hover:bg-surface-800">{{ r.etiqueta }}</button>
            </li>
        </ul>
        <div v-else-if="tipo && !id && !buscando && q" class="text-xs text-surface-400">Sin resultados.</div>
    </div>
</template>
