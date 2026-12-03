<script setup>
import { ref, watch, computed } from 'vue';
import { router } from '@inertiajs/vue3';

const props = defineProps({
    tryoutId: {
        type: [Number, String],
        required: true,
    },
    questions: {
        type: Array,
        required: true,
    },
});

const emit = defineEmits(['edit-question']);

const localQuestions = ref([]);
const draggedIndex = ref(null);
const dragOverIndex = ref(null);
const isSaving = ref(false);
const filterType = ref('ALL');

// Salin & simpan nomor urut awal untuk deteksi perubahan
const syncQuestions = (list) => {
    localQuestions.value = list.map((q, idx) => ({
        ...q,
        initialNumber: idx + 1,
    }));
};

watch(
    () => props.questions,
    (newVal) => syncQuestions(newVal || []),
    { immediate: true, deep: true }
);

const hasChanges = computed(() => {
    if (localQuestions.value.length !== props.questions.length) return false;
    return localQuestions.value.some((q, idx) => q.id !== props.questions[idx]?.id);
});

const filteredQuestions = computed(() => {
    if (filterType.value === 'ALL') return localQuestions.value;
    return localQuestions.value.filter(
        (q) => (q.type || '').toUpperCase() === filterType.value
    );
});

// Drag & Drop hanya aktif saat menampilkan SEMUA soal agar nomor lintas kategori tidak kacau
const isDragEnabled = computed(() => filterType.value === 'ALL' && !isSaving.value);

const onDragStart = (index, event) => {
    if (!isDragEnabled.value) return;
    draggedIndex.value = index;
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', String(index));
};

const onDragOver = (index) => {
    if (!isDragEnabled.value || draggedIndex.value === null) return;
    if (dragOverIndex.value !== index) {
        dragOverIndex.value = index;
    }
};

const onDrop = (targetIndex) => {
    if (!isDragEnabled.value || draggedIndex.value === null) return;

    const fromIndex = draggedIndex.value;
    if (fromIndex !== targetIndex) {
        const updated = [...localQuestions.value];
        const [movedItem] = updated.splice(fromIndex, 1);
        updated.splice(targetIndex, 0, movedItem);
        localQuestions.value = updated;
    }

    draggedIndex.value = null;
    dragOverIndex.value = null;
};

const onDragEnd = () => {
    draggedIndex.value = null;
    dragOverIndex.value = null;
};

const resetOrder = () => {
    syncQuestions(props.questions || []);
};

const saveOrder = () => {
    if (!hasChanges.value || isSaving.value) return;
    isSaving.value = true;

    router.post(
        route('admin.tryouts.questions.reorder', props.tryoutId),
        {
            ordered_ids: localQuestions.value.map((q) => q.id),
        },
        {
            preserveScroll: true,
            onFinish: () => {
                isSaving.value = false;
            },
        }
    );
};

// Bersihkan tag HTML dari rich text editor untuk cuplikan kartu
const getPreviewText = (q) => {
    const raw = q.question_text || q.question || q.content || '';
    const plain = raw.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
    return plain || '(Soal berbasis gambar)';
};

const getTypeBadgeClass = (type) => {
    const t = (type || '').toUpperCase();
    if (t === 'TWK') return 'bg-blue-100 text-blue-700 border-blue-200';
    if (t === 'TIU') return 'bg-emerald-100 text-emerald-700 border-emerald-200';
    if (t === 'TKP') return 'bg-amber-100 text-amber-700 border-amber-200';
    return 'bg-slate-100 text-slate-700 border-slate-200';
};
</script>

<template>
    <div class="space-y-4">
        <!-- Toolbar Sticky -->
        <div
            class="sticky top-2 z-20 flex flex-col gap-3 rounded-xl border border-slate-200 bg-white/95 p-3.5 shadow-sm backdrop-blur sm:flex-row sm:items-center sm:justify-between"
        >
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs font-semibold uppercase tracking-wider text-slate-500">
                    Filter:
                </span>
                <button
                    v-for="tab in ['ALL', 'TWK', 'TIU', 'TKP']"
                    :key="tab"
                    type="button"
                    @click="filterType = tab"
                    :class="[
                        'rounded-lg px-2.5 py-1 text-xs font-semibold transition',
                        filterType === tab
                            ? 'bg-indigo-600 text-white shadow-sm'
                            : 'bg-slate-100 text-slate-600 hover:bg-slate-200',
                    ]"
                >
                    {{ tab === 'ALL' ? `Semua (${localQuestions.length})` : tab }}
                </button>
            </div>

            <div class="flex items-center gap-2 self-end sm:self-auto">
                <span
                    v-if="filterType !== 'ALL'"
                    class="text-xs text-amber-600"
                >
                    Pilih "Semua" untuk drag & drop
                </span>

                <button
                    v-if="hasChanges"
                    type="button"
                    @click="resetOrder"
                    :disabled="isSaving"
                    class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50"
                >
                    Batal
                </button>

                <button
                    type="button"
                    @click="saveOrder"
                    :disabled="!hasChanges || isSaving"
                    :class="[
                        'rounded-lg px-4 py-1.5 text-xs font-semibold text-white transition',
                        hasChanges
                            ? 'bg-indigo-600 shadow-sm hover:bg-indigo-700'
                            : 'cursor-not-allowed bg-slate-300',
                    ]"
                >
                    {{ isSaving ? 'Menyimpan...' : 'Simpan Urutan' }}
                </button>
            </div>
        </div>

        <!-- Grid Kartu Soal -->
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5">
            <div
                v-for="(question, idx) in filteredQuestions"
                :key="question.id"
                :draggable="isDragEnabled"
                @dragstart="onDragStart(idx, $event)"
                @dragover.prevent="onDragOver(idx)"
                @drop.prevent="onDrop(idx)"
                @dragend="onDragEnd"
                :class="[
                    'group relative flex flex-col justify-between rounded-xl border bg-white p-3 transition-all select-none',
                    isDragEnabled ? 'cursor-grab active:cursor-grabbing' : 'cursor-default',
                    draggedIndex === idx
                        ? 'scale-95 border-indigo-400 opacity-40'
                        : dragOverIndex === idx
                          ? 'scale-[1.02] border-2 border-dashed border-indigo-500 bg-indigo-50/40'
                          : 'border-slate-200 hover:border-indigo-300 hover:shadow-md',
                ]"
            >
                <!-- Header Kartu: Nomor & Tipe -->
                <div>
                    <div class="mb-2 flex items-center justify-between gap-1">
                        <div class="flex items-center gap-1.5">
                            <span
                                class="inline-flex h-6 min-w-[1.75rem] items-center justify-center rounded-md bg-slate-900 px-1.5 text-xs font-bold text-white"
                            >
                                #{{ filterType === 'ALL' ? idx + 1 : question.initialNumber }}
                            </span>

                            <span
                                v-if="filterType === 'ALL' && question.initialNumber !== idx + 1"
                                class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-800"
                            >
                                dari #{{ question.initialNumber }}
                            </span>
                        </div>

                        <span
                            v-if="question.type"
                            :class="[
                                'rounded-md border px-1.5 py-0.5 text-[10px] font-bold uppercase',
                                getTypeBadgeClass(question.type),
                            ]"
                        >
                            {{ question.type }}
                        </span>
                    </div>

                    <!-- Cuplikan Isi Soal -->
                    <p class="line-clamp-2 text-xs leading-relaxed text-slate-600">
                        {{ getPreviewText(question) }}
                    </p>
                </div>

                <!-- Footer Kartu: Indikator Gambar & Tombol Edit -->
                <div class="mt-3 flex items-center justify-between border-t border-slate-100 pt-2">
                    <div class="flex items-center gap-1.5 text-[11px] text-slate-400">
                        <span
                            v-if="question.image"
                            class="inline-flex items-center gap-0.5 rounded bg-purple-50 px-1.5 py-0.5 text-[10px] font-medium text-purple-600"
                        >
                            Gambar
                        </span>
                        <span v-else class="truncate max-w-[85px]">
                            {{ question.sub_category || 'Umum' }}
                        </span>
                    </div>

                    <button
                        type="button"
                        @click.stop="emit('edit-question', question)"
                        class="text-[11px] font-semibold text-indigo-600 opacity-80 hover:text-indigo-800 hover:underline group-hover:opacity-100"
                    >
                        Edit
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>