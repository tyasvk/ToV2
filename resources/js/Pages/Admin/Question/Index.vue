<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, Link, router } from '@inertiajs/vue3';
import { ref, watch, computed } from 'vue';
import draggable from 'vuedraggable';
import axios from 'axios';

import { QuillEditor } from '@vueup/vue-quill';
import '@vueup/vue-quill/dist/vue-quill.snow.css';

// Daftarkan ekstensi gambar ala Word menggunakan quill.constructor dari event @ready
let isQuillBlotRegistered = false;
const registerWordLikeImage = (QuillClass) => {
    if (!QuillClass || isQuillBlotRegistered) return false;
    try {
        const BaseImage = QuillClass.import('formats/image');
        class WordLikeImage extends BaseImage {
            static formats(domNode) {
                const formats = super.formats(domNode) || {};
                if (domNode.hasAttribute('style')) {
                    formats.style = domNode.getAttribute('style');
                }
                if (domNode.hasAttribute('width')) {
                    formats.width = domNode.getAttribute('width');
                }
                return formats;
            }
            format(name, value) {
                if (name === 'style' || name === 'width') {
                    if (value) {
                        this.domNode.setAttribute(name, value);
                    } else {
                        this.domNode.removeAttribute(name);
                    }
                } else {
                    super.format(name, value);
                }
            }
        }
        QuillClass.register(WordLikeImage, true);
        isQuillBlotRegistered = true;
        return true;
    } catch (e) {
        console.warn('Gagal mendaftarkan WordLikeImage:', e);
        return false;
    }
};

const props = defineProps({
    tryout: Object,
    questions: Array
});

// Deteksi Kategori Tryout
const isSKB = computed(() => props.tryout?.category === 'skb');

// --- DAFTAR MATERI SUBTES SKD BKN ---
const materiOptions = {
    TWK: ['Empat Konsensus Kebangsaan', 'Nasionalisme', 'Bela Negara', 'Integritas', 'Bahasa Indonesia'],
    TIU: ['Penalaran Induktif', 'Silogisme', 'Analitis', 'Berhitung', 'Deret Angka', 'Perbandingan Kuantitatif', 'Soal Cerita', 'Analogi Gambar', 'Penalaran Matriks', 'Serial Gambar'],
    TKP: ['Pelayanan Publik', 'Profesionalisme', 'Jejaring Kerja', 'Sosial Budaya', 'Teknologi Informasi dan Komunikasi', 'Anti Radikalisme']
};

const parseData = (data) => {
    if (typeof data === 'string') {
        try { return JSON.parse(data); } catch (e) { return null; }
    }
    return data;
};

const formatQuestions = (questions) => {
    return questions.map(q => ({
        ...q,
        options: parseData(q.options) || { a: '', b: '', c: '', d: '', e: '' },
        option_images: parseData(q.option_images) || { a: null, b: null, c: null, d: null, e: null },
        tkp_scores: parseData(q.tkp_scores) || { a: '', b: '', c: '', d: '', e: '' }
    }));
};

const localQuestions = ref(formatQuestions(props.questions));
const expandedId = ref(null);
const isModalOpen = ref(false);
const fileInput = ref(null);
const questionImageInput = ref(null);

// --- STATE HAPUS KOLEKTIF (CHECKBOX) ---
const selectedIds = ref([]);
const isBulkDeleting = ref(false);

const isSelected = (id) => selectedIds.value.includes(id);

const toggleSelectQuestion = (id) => {
    const idx = selectedIds.value.indexOf(id);
    if (idx === -1) {
        selectedIds.value.push(id);
    } else {
        selectedIds.value.splice(idx, 1);
    }
};

// --- STATE TAMPILAN LIST VS GRID ---
const viewMode = ref('list'); // 'list' | 'grid'
const gridTypeFilter = ref('ALL'); // 'ALL' | 'TWK' | 'TIU' | 'TKP'
const isReordering = ref(false);
const reorderSaved = ref(false);
let reorderSavedTimer = null;

const typeCounts = computed(() => {
    const counts = { ALL: localQuestions.value.length, TWK: 0, TIU: 0, TKP: 0 };
    for (const q of localQuestions.value) {
        const t = (q.type || '').toUpperCase();
        if (counts[t] !== undefined) counts[t]++;
    }
    return counts;
});

const targetSelectableQuestions = computed(() => {
    if (viewMode.value === 'grid' && gridTypeFilter.value !== 'ALL') {
        return localQuestions.value.filter(
            q => (q.type || '').toUpperCase() === gridTypeFilter.value
        );
    }
    return localQuestions.value;
});

const isAllSelected = computed(() => {
    const targets = targetSelectableQuestions.value;
    if (targets.length === 0) return false;
    return targets.every(q => selectedIds.value.includes(q.id));
});

const isIndeterminate = computed(() => {
    const targets = targetSelectableQuestions.value;
    if (targets.length === 0) return false;
    const count = targets.filter(q => selectedIds.value.includes(q.id)).length;
    return count > 0 && count < targets.length;
});

const toggleSelectAll = () => {
    const targetIds = targetSelectableQuestions.value.map(q => q.id);
    if (isAllSelected.value) {
        const targetSet = new Set(targetIds);
        selectedIds.value = selectedIds.value.filter(id => !targetSet.has(id));
    } else {
        const merged = new Set([...selectedIds.value, ...targetIds]);
        selectedIds.value = Array.from(merged);
    }
};

const clearSelection = () => {
    selectedIds.value = [];
};

const bulkDeleteSelected = () => {
    const count = selectedIds.value.length;
    if (count === 0 || isBulkDeleting.value) return;

    if (!confirm(`Yakin ingin menghapus ${count} soal yang dipilih secara permanen?`)) {
        return;
    }

    isBulkDeleting.value = true;

    try {
        const targetUrl = route().has('admin.tryouts.questions.bulk-destroy')
            ? route('admin.tryouts.questions.bulk-destroy', props.tryout.id)
            : `/admin/tryouts/${props.tryout.id}/questions-bulk`;

        router.delete(targetUrl, {
            data: { ids: selectedIds.value },
            preserveScroll: true,
            onSuccess: () => {
                selectedIds.value = [];
            },
            onError: (errors) => {
                alert('Gagal menghapus soal: ' + Object.values(errors).join('\n'));
            },
            onFinish: () => {
                isBulkDeleting.value = false;
            },
        });
    } catch (error) {
        isBulkDeleting.value = false;
        alert('Terjadi kesalahan: ' + (error?.message || 'Route tidak ditemukan.'));
    }
};

const getPlainSnippet = (html) => {
    if (!html) return '';
    return html
        .replace(/<[^>]*>/g, ' ')
        .replace(/&nbsp;/g, ' ')
        .replace(/&amp;/g, '&')
        .replace(/&lt;/g, '<')
        .replace(/&gt;/g, '>')
        .replace(/\s+/g, ' ')
        .trim();
};

const hasInlineImage = (html) => {
    return typeof html === 'string' && /<img\b/i.test(html);
};

const getTypeBadgeClass = (type) => {
    const t = (type || '').toUpperCase();
    if (t === 'TWK') return 'bg-blue-50 text-blue-700 border-blue-200';
    if (t === 'TIU') return 'bg-emerald-50 text-emerald-700 border-emerald-200';
    if (t === 'TKP') return 'bg-amber-50 text-amber-700 border-amber-200';
    if (t === 'SKB') return 'bg-purple-50 text-purple-700 border-purple-200';
    return 'bg-slate-100 text-slate-700 border-slate-200';
};

const hasValidKey = (q) => {
    if (!isSKB.value && q.type === 'TKP') {
        const scores = q.tkp_scores || {};
        return ['a', 'b', 'c', 'd', 'e'].some(k => scores[k] !== '' && scores[k] !== null && scores[k] !== undefined);
    }
    return Boolean(q.correct_answer);
};

// --- STATE EDITOR PERTANYAAN & PEMBAHASAN ALA WORD (NON-REACTIVE AGAR TIDAK TERBUNGKUS PROXY VUE) ---
const editors = {
    question: null,
    explanation: null,
};
const selectedImgs = {
    question: null,
    explanation: null,
};
const lastSelectionIndices = {
    question: null,
    explanation: null,
};

const questionInlineImageInput = ref(null);
const explanationInlineImageInput = ref(null);

const uploadingInline = ref({
    question: false,
    explanation: false,
});

const selectedImgState = ref({
    question: { active: false, width: '' },
    explanation: { active: false, width: '' },
});

// Optimasi & kompresi otomatis di browser agar lolos limit upload_max_filesize PHP & tetap tajam
const optimizeImageFile = (file) => {
    return new Promise((resolve) => {
        if (!file.type.startsWith('image/') || file.type === 'image/gif' || file.size <= 1024 * 1024) {
            resolve(file);
            return;
        }

        const img = new Image();
        const objectUrl = URL.createObjectURL(file);

        img.onload = () => {
            URL.revokeObjectURL(objectUrl);
            const maxDim = 1600;
            let { width, height } = img;

            if (width > maxDim || height > maxDim) {
                if (width > height) {
                    height = Math.round((height * maxDim) / width);
                    width = maxDim;
                } else {
                    width = Math.round((width * maxDim) / height);
                    height = maxDim;
                }
            }

            const canvas = document.createElement('canvas');
            canvas.width = width;
            canvas.height = height;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(img, 0, 0, width, height);

            canvas.toBlob(
                (blob) => {
                    if (blob && blob.size < file.size) {
                        resolve(new File([blob], 'inline-image.webp', { type: 'image/webp' }));
                    } else {
                        resolve(file);
                    }
                },
                'image/webp',
                0.85
            );
        };

        img.onerror = () => {
            URL.revokeObjectURL(objectUrl);
            resolve(file);
        };

        img.src = objectUrl;
    });
};

const syncEditorContent = (target) => {
    const quill = editors[target];
    if (!quill) return;
    if (target === 'question') {
        form.content = quill.root.innerHTML;
    } else {
        form.explanation = quill.root.innerHTML;
    }
};

const uploadAndInsertInlineImage = async (target, rawFile) => {
    const quill = editors[target];
    if (!rawFile || !rawFile.type.startsWith('image/')) return;
    if (!quill) return;

    uploadingInline.value[target] = true;

    try {
        const processedFile = await optimizeImageFile(rawFile);
        const formData = new FormData();
        formData.append('image', processedFile, processedFile.name || 'clipboard.png');

        const res = await axios.post('/admin/questions/upload-image', formData, {
            headers: {
                'Content-Type': 'multipart/form-data',
                'Accept': 'application/json',
            }
        });

        if (res.data?.url) {
            const maxIndex = Math.max(0, quill.getLength() - 1);
            const currentRange = quill.getSelection();
            const savedIndex = lastSelectionIndices[target];
            const rawIndex = currentRange ? currentRange.index : (savedIndex !== null ? savedIndex : maxIndex);
            const insertIndex = Math.min(Math.max(0, rawIndex), maxIndex);

            quill.insertEmbed(insertIndex, 'image', res.data.url, 'user');
            lastSelectionIndices[target] = insertIndex + 1;

            setTimeout(() => {
                const activeQuill = editors[target];
                if (!activeQuill) return;
                const imgs = activeQuill.root.querySelectorAll(`img[src="${res.data.url}"]`);
                const insertedImg = imgs[imgs.length - 1];
                if (insertedImg) {
                    insertedImg.style.display = 'block';
                    insertedImg.style.maxWidth = '100%';
                    insertedImg.style.width = '60%';
                    insertedImg.style.height = 'auto';
                    insertedImg.style.margin = '10px auto';
                    insertedImg.style.borderRadius = '8px';

                    selectedImgs[target] = insertedImg;
                    selectedImgState.value[target] = {
                        active: true,
                        width: '60%',
                    };
                }
                syncEditorContent(target);
            }, 30);
        }
    } catch (error) {
        const serverMsg =
            error.response?.data?.errors?.image?.[0] ||
            error.response?.data?.message ||
            (error.response?.status ? `HTTP Error ${error.response.status}` : error.message);
        alert(`Gagal mengunggah gambar: ${serverMsg}`);
    } finally {
        uploadingInline.value[target] = false;
    }
};

const handleInlineImageFileChange = async (target, event) => {
    const file = event.target.files?.[0];
    if (file) {
        await uploadAndInsertInlineImage(target, file);
    }
    event.target.value = '';
};

const setupWordLikeEditor = (target, quill) => {
    editors[target] = quill;
    const justRegistered = registerWordLikeImage(quill.constructor);
    const initialHtml = target === 'question' ? form.content : form.explanation;

    if (justRegistered && initialHtml) {
        quill.clipboard.dangerouslyPasteHTML(initialHtml);
    }

    // Simpan posisi kursor terakhir sebelum editor kehilangan fokus
    quill.on('selection-change', (range) => {
        if (range) {
            lastSelectionIndices[target] = range.index;
        }
    });

    // 1. Override tombol 'image' pada toolbar Quill agar upload ke server
    const toolbar = quill.getModule('toolbar');
    if (toolbar) {
        toolbar.addHandler('image', () => {
            if (target === 'question') {
                questionInlineImageInput.value?.click();
            } else {
                explanationInlineImageInput.value?.click();
            }
        });
    }

    // 2. Tangkap Paste Gambar langsung dari Word / Screenshot (Ctrl+V)
    quill.root.addEventListener('paste', async (e) => {
        const items = e.clipboardData?.items;
        if (!items) return;

        const imageItem = Array.from(items).find(item => item.type.startsWith('image/'));
        if (imageItem) {
            e.preventDefault();
            e.stopPropagation();
            const file = imageItem.getAsFile();
            if (file) {
                await uploadAndInsertInlineImage(target, file);
            }
        }
    }, true);

    // 3. Tangkap Drag & Drop gambar dari komputer ke area editor
    quill.root.addEventListener('drop', async (e) => {
        const files = e.dataTransfer?.files;
        if (!files || files.length === 0) return;

        const imageFile = Array.from(files).find(f => f.type.startsWith('image/'));
        if (imageFile) {
            e.preventDefault();
            e.stopPropagation();
            await uploadAndInsertInlineImage(target, imageFile);
        }
    }, true);

    // 4. Deteksi klik pada gambar di dalam editor untuk memunculkan pengaturan ukuran & posisi
    quill.root.addEventListener('click', (e) => {
        if (e.target && e.target.tagName === 'IMG') {
            selectedImgs[target] = e.target;
            selectedImgState.value[target] = {
                active: true,
                width: e.target.style.width || '',
            };
        } else {
            selectedImgs[target] = null;
            selectedImgState.value[target] = {
                active: false,
                width: '',
            };
        }
    });
};

const onQuestionEditorReady = (quill) => setupWordLikeEditor('question', quill);
const onExplanationEditorReady = (quill) => setupWordLikeEditor('explanation', quill);

const setSelectedImgWidth = (target, width) => {
    const img = selectedImgs[target];
    if (!img || !editors[target]) return;
    img.style.width = width;
    img.style.maxWidth = '100%';
    img.style.height = 'auto';
    selectedImgState.value[target].width = width;
    syncEditorContent(target);
};

const setSelectedImgAlign = (target, align) => {
    const img = selectedImgs[target];
    if (!img || !editors[target]) return;
    img.style.display = 'block';
    img.style.marginTop = '10px';
    img.style.marginBottom = '10px';

    if (align === 'center') {
        img.style.marginLeft = 'auto';
        img.style.marginRight = 'auto';
    } else if (align === 'right') {
        img.style.marginLeft = 'auto';
        img.style.marginRight = '0';
    } else {
        img.style.marginLeft = '0';
        img.style.marginRight = 'auto';
    }
    syncEditorContent(target);
};

const removeSelectedImg = (target) => {
    const img = selectedImgs[target];
    if (!img || !editors[target]) return;
    img.remove();
    selectedImgs[target] = null;
    selectedImgState.value[target] = { active: false, width: '' };
    syncEditorContent(target);
};

// --- STATE UNTUK GENERATOR & KELOLA BOT ---
const isDummyModalOpen = ref(false);
const isManageDummyModalOpen = ref(false);
const dummyList = ref([]);
const isFetchingDummies = ref(false);

const dummyForm = useForm({
    amount: 50,
});

const submitDummies = () => {
    const requestedAmount = dummyForm.amount; 
    
    dummyForm.post(route('admin.tryouts.dummies', props.tryout.id), {
        onSuccess: () => {
            isDummyModalOpen.value = false;
            dummyForm.reset();
            alert(`Berhasil membuat ${requestedAmount} peserta fiktif!`);
        }
    });
};

const openManageDummies = async () => {
    isManageDummyModalOpen.value = true;
    isFetchingDummies.value = true;
    try {
        const res = await axios.get(`/admin/tryouts/${props.tryout.id}/dummies`);
        dummyList.value = res.data;
    } catch (error) {
        console.error('Gagal mengambil data bot', error);
    } finally {
        isFetchingDummies.value = false;
    }
};

const clearAllDummies = () => {
    if (confirm('Yakin ingin menghapus SEMUA peserta bot di Tryout ini? Aksi ini tidak dapat dibatalkan.')) {
        router.delete(`/admin/tryouts/${props.tryout.id}/dummies`, {
            preserveScroll: true,
            onSuccess: () => {
                isManageDummyModalOpen.value = false;
                dummyList.value = [];
                alert('Semua bot berhasil dihapus!');
            }
        });
    }
};

const existingImages = ref({
    question: null,
    options: { a: null, b: null, c: null, d: null, e: null }
});

const imagePreviews = ref({
    question: null,
    options: { a: null, b: null, c: null, d: null, e: null }
});

watch(() => props.questions, (newVal) => {
    localQuestions.value = formatQuestions(newVal);
    const validIds = new Set(newVal.map(q => q.id));
    selectedIds.value = selectedIds.value.filter(id => validIds.has(id));
}, { deep: true });

const backUrl = computed(() => {
    if (props.tryout?.type === 'akbar') return '/admin/tryout-akbar';
    if (props.tryout?.type === 'adidaya') return '/admin/adidaya-manage';
    return '/admin/tryouts';
});

const triggerImport = () => { fileInput.value.click(); };

const handleImport = (event) => {
    const file = event.target.files[0];
    if (!file) return;
    if (!confirm('Impor soal dari file ini?')) { 
        event.target.value = null; 
        return; 
    }

    const formData = new FormData();
    formData.append('file', file);

    router.post(route('admin.tryouts.questions.import', props.tryout.id), formData, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => { 
            event.target.value = null; 
            alert('Berhasil! Soal telah diimpor ke database.'); 
        },
        onError: (errors) => {
            event.target.value = null;
            alert('Gagal mengimpor file: \n' + Object.values(errors).join('\n'));
        }
    });
};

const handleDragEnd = () => {
    const ids = localQuestions.value.map(q => q.id);
    isReordering.value = true;
    reorderSaved.value = false;

    router.patch(route('admin.questions.reorder'), { ids }, {
        preserveScroll: true,
        onFinish: () => {
            isReordering.value = false;
            reorderSaved.value = true;
            if (reorderSavedTimer) clearTimeout(reorderSavedTimer);
            reorderSavedTimer = setTimeout(() => {
                reorderSaved.value = false;
            }, 2500);
        }
    });
};

const form = useForm({
    id: null,
    type: isSKB.value ? 'SKB' : 'TWK',
    sub_category: isSKB.value ? '' : 'Empat Konsensus Kebangsaan',
    content: '',
    image: null,
    remove_image: false,
    options: { a: '', b: '', c: '', d: '', e: '' },
    option_images: { a: null, b: null, c: null, d: null, e: null },
    correct_answer: 'A',
    tkp_scores: { a: '', b: '', c: '', d: '', e: '' },
    explanation: ''
});

const currentMateriList = computed(() => !isSKB.value && materiOptions[form.type] ? materiOptions[form.type] : []);

watch(() => form.type, (newType) => {
    if (!isSKB.value && newType && materiOptions[newType] && !materiOptions[newType].includes(form.sub_category)) {
        form.sub_category = materiOptions[newType][0];
    }
});

const handleImagePreview = (event, type, opt = null) => {
    const file = event.target.files[0];
    if (type === 'question') {
        form.image = file || null;
        if (file) {
            form.remove_image = false;
        }
        if (imagePreviews.value.question) URL.revokeObjectURL(imagePreviews.value.question);
        imagePreviews.value.question = file ? URL.createObjectURL(file) : null;
    } else if (type === 'option') {
        form.option_images[opt] = file || null;
        if (imagePreviews.value.options[opt]) URL.revokeObjectURL(imagePreviews.value.options[opt]);
        imagePreviews.value.options[opt] = file ? URL.createObjectURL(file) : null;
    }
};

// Hapus Gambar Header Soal (baik preview file baru maupun gambar tersimpan)
const removeQuestionHeaderImage = () => {
    form.image = null;
    if (imagePreviews.value.question) {
        URL.revokeObjectURL(imagePreviews.value.question);
        imagePreviews.value.question = null;
    }
    if (existingImages.value.question) {
        existingImages.value.question = null;
        form.remove_image = true;
    }
    if (questionImageInput.value) {
        questionImageInput.value.value = '';
    }
};

const resetEditorInlineState = () => {
    selectedImgs.question = null;
    selectedImgs.explanation = null;
    lastSelectionIndices.question = null;
    lastSelectionIndices.explanation = null;
    selectedImgState.value = {
        question: { active: false, width: '' },
        explanation: { active: false, width: '' },
    };
};

const closeModal = () => {
    isModalOpen.value = false;
    editors.question = null;
    editors.explanation = null;
    resetEditorInlineState();
};

const openCreateModal = () => {
    form.reset();
    if (form.clearErrors) form.clearErrors(); 
    resetEditorInlineState();
    
    form.id = null;
    form.type = isSKB.value ? 'SKB' : 'TWK';
    form.sub_category = isSKB.value ? '' : 'Empat Konsensus Kebangsaan';
    form.content = '';
    form.image = null;
    form.remove_image = false;
    form.options = { a: '', b: '', c: '', d: '', e: '' };
    form.option_images = { a: null, b: null, c: null, d: null, e: null };
    form.correct_answer = 'A';
    form.tkp_scores = { a: '', b: '', c: '', d: '', e: '' };
    form.explanation = '';
    
    existingImages.value = { question: null, options: { a: null, b: null, c: null, d: null, e: null } };
    imagePreviews.value = { question: null, options: { a: null, b: null, c: null, d: null, e: null } };
    if (questionImageInput.value) questionImageInput.value.value = '';
    
    isModalOpen.value = true;
};

const openEditModal = (q) => {
    if (form.clearErrors) form.clearErrors(); 
    resetEditorInlineState();
    
    form.id = q.id;
    form.type = isSKB.value ? 'SKB' : (q.type || 'TWK');
    form.sub_category = q.sub_category || q.materi || (isSKB.value ? '' : materiOptions[form.type][0]);
    form.content = q.content || '';
    form.image = null; 
    form.remove_image = false;
    form.options = { ...q.options };
    form.option_images = { a: null, b: null, c: null, d: null, e: null }; 
    form.correct_answer = q.correct_answer || 'A';
    form.tkp_scores = { ...q.tkp_scores };
    form.explanation = q.explanation || '';

    existingImages.value = { question: q.image || null, options: { ...q.option_images } };
    imagePreviews.value = { question: null, options: { a: null, b: null, c: null, d: null, e: null } };
    if (questionImageInput.value) questionImageInput.value.value = '';
    
    isModalOpen.value = true;
};

const submit = () => {
    if (form.id) {
        form.transform((data) => ({
            ...data,
            remove_image: data.remove_image ? 1 : 0,
            _method: 'PUT',
        })).post(route('admin.tryouts.questions.update', [props.tryout.id, form.id]), {
            onSuccess: () => { closeModal(); form.reset(); },
            forceFormData: true,
            preserveScroll: true
        });
    } else {
        form.post(route('admin.tryouts.questions.store', props.tryout.id), {
            onSuccess: () => { closeModal(); form.reset(); },
            forceFormData: true,
            preserveScroll: true
        });
    }
};

const deleteQuestion = (id) => {
    if (confirm('Hapus soal ini?')) {
        router.delete(route('admin.tryouts.questions.destroy', [props.tryout.id, id]), {
            preserveScroll: true,
            onSuccess: () => {
                selectedIds.value = selectedIds.value.filter(item => item !== id);
            }
        });
    }
};

const toggleAccordion = (id) => { expandedId.value = expandedId.value === id ? null : id; };
</script>

<template>
    <Head :title="'Bank Soal - ' + tryout.title" />

    <AuthenticatedLayout>
        <div class="max-w-5xl mx-auto py-8 px-4 sm:px-6">
            <!-- Header Halaman -->
            <div class="bg-white p-6 md:p-8 rounded-2xl border border-slate-200 shadow-sm flex flex-col md:flex-row md:items-center justify-between gap-5 mb-6 relative overflow-hidden">
                <div class="absolute right-0 top-0 w-64 h-64 bg-indigo-50 rounded-full blur-[60px] pointer-events-none -mr-20 -mt-20"></div>
                
                <div class="relative z-10">
                    <Link :href="backUrl" class="text-xs font-semibold text-slate-500 hover:text-indigo-600 mb-2 block">&larr; Kembali ke List</Link>
                    <h1 class="text-2xl md:text-3xl font-medium text-slate-900 tracking-tight">{{ tryout.title }}</h1>
                    
                    <div class="flex items-center gap-3 mt-2">
                        <span class="px-2 py-0.5 bg-slate-900 text-white text-[10px] font-black uppercase tracking-widest rounded-md">
                            {{ isSKB ? 'KATEGORI: SKB' : 'KATEGORI: SKD' }}
                        </span>
                        <p class="text-sm text-slate-500 font-medium">Mengelola {{ questions.length }} butir soal</p>
                    </div>
                </div>

                <div class="relative z-10 flex flex-wrap gap-3">
                    <input type="file" ref="fileInput" class="hidden" accept=".csv, .xlsx" @change="handleImport" />
                    
                    <!-- TOMBOL GENERATE & KELOLA BOT -->
                    <div class="flex bg-white rounded-xl shadow-sm border border-purple-300 overflow-hidden">
                        <button @click="isDummyModalOpen = true" class="px-4 py-2.5 text-purple-700 hover:bg-purple-50 font-semibold text-sm transition active:scale-95 flex items-center gap-1.5">
                            🤖 Bot Peserta
                        </button>
                        <div class="w-px bg-purple-200"></div>
                        <button @click="openManageDummies" class="px-3 py-2.5 bg-purple-50 text-purple-700 hover:bg-purple-100 font-semibold text-sm transition" title="Lihat & Hapus Bot">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                            </svg>
                        </button>
                    </div>

                    <button @click="triggerImport" class="px-5 py-2.5 bg-white border border-slate-300 text-slate-700 rounded-xl font-semibold text-sm hover:bg-slate-50 transition shadow-sm">
                        Import
                    </button>
                    <button @click="openCreateModal" class="px-5 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl font-semibold text-sm shadow-sm transition active:scale-95">
                        + Tambah Soal
                    </button>
                </div>
            </div>

            <!-- Toolbar Switcher Tampilan (List vs Grid) & Kontrol Hapus Kolektif -->
            <div v-if="localQuestions.length > 0" class="bg-white p-3.5 rounded-2xl border border-slate-200 shadow-sm mb-5 flex flex-col gap-3">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <!-- Checkbox Pilih Semua -->
                        <label class="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-slate-50 border border-slate-200 hover:bg-slate-100 cursor-pointer select-none transition">
                            <input
                                type="checkbox"
                                :checked="isAllSelected"
                                :indeterminate="isIndeterminate"
                                @change="toggleSelectAll"
                                class="w-4 h-4 rounded border-slate-300 text-rose-600 focus:ring-rose-500 cursor-pointer"
                            />
                            <span class="text-xs font-bold text-slate-700">
                                Pilih Semua
                            </span>
                        </label>

                        <div class="inline-flex rounded-xl bg-slate-100 p-1 border border-slate-200/70">
                            <button
                                type="button"
                                @click="viewMode = 'list'"
                                :class="[
                                    'inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg text-xs font-bold transition',
                                    viewMode === 'list'
                                        ? 'bg-white text-slate-900 shadow-sm'
                                        : 'text-slate-500 hover:text-slate-800'
                                ]"
                            >
                                <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" />
                                </svg>
                                Tampilan List
                            </button>
                            <button
                                type="button"
                                @click="viewMode = 'grid'"
                                :class="[
                                    'inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg text-xs font-bold transition',
                                    viewMode === 'grid'
                                        ? 'bg-white text-indigo-600 shadow-sm'
                                        : 'text-slate-500 hover:text-slate-800'
                                ]"
                            >
                                <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 5a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1H5a1 1 0 01-1-1V5zM14 5a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1h-4a1 1 0 01-1-1V5zM4 15a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1H5a1 1 0 01-1-1v-4zM14 15a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1h-4a1 1 0 01-1-1v-4z" />
                                </svg>
                                Grid Soal (Drag & Drop)
                            </button>
                        </div>

                        <!-- Highlight Filter Kategori di Mode Grid (khusus SKD) -->
                        <div v-if="viewMode === 'grid' && !isSKB" class="flex items-center gap-1 pl-1">
                            <button
                                v-for="tab in ['ALL', 'TWK', 'TIU', 'TKP']"
                                :key="tab"
                                type="button"
                                @click="gridTypeFilter = tab"
                                :class="[
                                    'px-2.5 py-1 rounded-lg text-[11px] font-bold transition border',
                                    gridTypeFilter === tab
                                        ? 'bg-indigo-600 text-white border-indigo-600 shadow-sm'
                                        : 'bg-slate-50 text-slate-600 border-slate-200 hover:bg-slate-100'
                                ]"
                            >
                                {{ tab === 'ALL' ? `Semua (${typeCounts.ALL})` : `${tab} (${typeCounts[tab]})` }}
                            </button>
                        </div>
                    </div>

                    <!-- Status Penyimpanan Urutan -->
                    <div class="flex items-center gap-2 text-xs">
                        <span v-if="isReordering" class="inline-flex items-center gap-1.5 text-indigo-600 font-semibold">
                            <span class="w-3 h-3 border-2 border-indigo-600 border-t-transparent rounded-full animate-spin"></span>
                            Menyimpan urutan...
                        </span>
                        <span v-else-if="reorderSaved" class="inline-flex items-center gap-1 text-emerald-600 font-semibold">
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" viewBox="0 0 20 20" fill="currentColor">
                                <path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd" />
                            </svg>
                            Urutan tersimpan
                        </span>
                        <span v-else class="text-slate-400 font-medium">
                            {{ viewMode === 'grid' ? 'Tarik kartu soal untuk menggeser urutan' : 'Tarik ikon garis di kiri untuk menggeser urutan' }}
                        </span>
                    </div>
                </div>

                <!-- Bar Aksi Hapus Kolektif (Muncul saat minimal 1 soal dicentang) -->
                <div
                    v-if="selectedIds.length > 0"
                    class="flex flex-wrap items-center justify-between gap-3 px-4 py-2.5 rounded-xl bg-rose-50 border border-rose-200"
                >
                    <div class="flex items-center gap-2 text-xs font-bold text-rose-800">
                        <span class="inline-flex items-center justify-center px-2 py-0.5 rounded-md bg-rose-600 text-white text-[11px] font-black">
                            {{ selectedIds.length }}
                        </span>
                        <span>soal dipilih untuk dihapus kolektif</span>
                    </div>

                    <div class="flex items-center gap-2">
                        <button
                            type="button"
                            @click="clearSelection"
                            :disabled="isBulkDeleting"
                            class="px-3 py-1.5 rounded-lg bg-white border border-rose-200 text-slate-600 hover:bg-slate-50 text-xs font-semibold transition disabled:opacity-50"
                        >
                            Batal Pilih
                        </button>
                        <button
                            type="button"
                            @click="bulkDeleteSelected"
                            :disabled="isBulkDeleting"
                            class="inline-flex items-center gap-1.5 px-4 py-1.5 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold shadow-sm transition active:scale-95 disabled:opacity-50"
                        >
                            <span v-if="isBulkDeleting" class="w-3.5 h-3.5 border-2 border-white/40 border-t-white rounded-full animate-spin"></span>
                            <svg v-else xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                            </svg>
                            <span>{{ isBulkDeleting ? 'Menghapus...' : `Hapus ${selectedIds.length} Soal` }}</span>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Kosong -->
            <div v-if="localQuestions.length === 0" class="bg-white rounded-2xl border border-slate-200 p-12 text-center shadow-sm">
                <p class="text-slate-400 font-medium">Belum ada soal tersedia.</p>
            </div>

            <!-- MODE 1: TAMPILAN LIST SOAL -->
            <draggable
                v-else-if="viewMode === 'list'"
                v-model="localQuestions"
                item-key="id"
                handle=".drag-handle"
                @end="handleDragEnd"
                ghost-class="opacity-30"
                class="space-y-4"
            >
                <template #item="{ element: q, index }">
                    <div
                        :class="[
                            'bg-white rounded-2xl border shadow-sm overflow-hidden transition-all',
                            isSelected(q.id) ? 'border-rose-400 ring-2 ring-rose-500/15' : 'border-slate-200'
                        ]"
                    >
                        <div class="px-6 py-4 flex items-center justify-between hover:bg-slate-50/50 transition">
                            <div class="flex items-center gap-3 min-w-0">
                                <div class="drag-handle cursor-grab active:cursor-grabbing text-slate-300 hover:text-indigo-600">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 8h16M4 16h16" /></svg>
                                </div>

                                <!-- Checkbox Hapus Kolektif di Samping Nomor Soal -->
                                <input
                                    type="checkbox"
                                    :checked="isSelected(q.id)"
                                    @change="toggleSelectQuestion(q.id)"
                                    @click.stop
                                    @mousedown.stop
                                    title="Pilih soal untuk hapus kolektif"
                                    class="w-4 h-4 shrink-0 rounded border-slate-300 text-rose-600 focus:ring-rose-500 cursor-pointer"
                                />

                                <span
                                    @click="toggleSelectQuestion(q.id)"
                                    :class="[
                                        'w-8 h-8 shrink-0 rounded-lg flex items-center justify-center text-[10px] font-bold cursor-pointer select-none transition',
                                        isSelected(q.id)
                                            ? 'bg-rose-600 text-white'
                                            : 'bg-slate-100 text-slate-500 hover:bg-slate-200'
                                    ]"
                                >
                                    #{{ index + 1 }}
                                </span>

                                <div @click="toggleAccordion(q.id)" class="cursor-pointer truncate flex items-center min-w-0">
                                    <span class="text-[10px] font-bold px-2 py-0.5 bg-indigo-100 text-indigo-700 rounded-md uppercase mr-2 shrink-0">{{ q.type }}</span>
                                    <span class="text-[9px] font-semibold px-2 py-0.5 bg-slate-100 border border-slate-200 text-slate-600 rounded-md mr-2 shrink-0">{{ q.sub_category || 'Umum' }}</span>
                                    <div class="text-sm font-semibold text-slate-800 line-clamp-1 inline-block align-middle max-w-sm html-content-preview" v-html="q.content || '[Gambar Soal]'"></div>
                                </div>
                            </div>
                            <div class="flex items-center gap-2 shrink-0">
                                <button @click.stop="openEditModal(q)" class="p-2 text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 rounded-lg transition"><svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path d="M15.2 3a2.8 2.8 0 10-4 4L4 14.8V18h3.2l7.2-7.2a2.8 2.8 0 000-4z"/></svg></button>
                                <button @click.stop="deleteQuestion(q.id)" class="p-2 text-slate-400 hover:text-red-600 hover:bg-red-50 rounded-lg transition"><svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path d="M3 6h18M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/></svg></button>
                            </div>
                        </div>
                        
                        <div v-if="expandedId === q.id" class="px-6 pb-6 pt-2 bg-slate-50/50 border-t border-slate-100">
                            <div v-if="q.image" class="mb-4">
                                <img :src="'/storage/' + q.image" class="h-32 rounded-lg border border-slate-200 shadow-sm" />
                            </div>

                            <div class="text-sm text-slate-700 mb-4 html-content" v-html="q.content"></div>
                            
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                                <div v-for="(val, key) in (q.options || {})" :key="key" 
                                    :class="[q.correct_answer === key.toUpperCase() ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-white border-slate-200']" 
                                    class="p-3 rounded-xl border text-xs flex justify-between min-w-0">
                                    <div class="flex flex-col min-w-0">
                                        <div class="font-medium flex items-start">
                                            <span class="uppercase font-bold mr-2 mt-0.5 shrink-0">{{ key }}.</span> 
                                            <div class="html-content min-w-0 break-words" v-html="val"></div>
                                        </div>
                                        <img v-if="q.option_images && q.option_images[key]" :src="'/storage/' + q.option_images[key]" class="h-16 mt-2 rounded border border-slate-200 object-contain shadow-sm bg-white" />
                                    </div>
                                    <span v-if="q.type === 'TKP' && q.tkp_scores" class="font-bold text-slate-400 shrink-0 ml-2">Poin: {{ q.tkp_scores[key] }}</span>
                                </div>
                            </div>

                            <div v-if="q.explanation" class="mt-4 p-4 rounded-xl bg-white border border-slate-200">
                                <div class="text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1.5">Pembahasan</div>
                                <div class="text-xs text-slate-700 html-content" v-html="q.explanation"></div>
                            </div>
                        </div>
                    </div>
                </template>
            </draggable>

            <!-- MODE 2: TAMPILAN GRID SOAL (DRAG & DROP) -->
            <draggable
                v-else
                v-model="localQuestions"
                item-key="id"
                @end="handleDragEnd"
                ghost-class="grid-drag-ghost"
                chosen-class="grid-drag-chosen"
                :animation="180"
                class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 gap-3.5"
            >
                <template #item="{ element: q, index }">
                    <div
                        :class="[
                            'group relative bg-white rounded-2xl border p-3.5 flex flex-col justify-between transition-all cursor-grab active:cursor-grabbing select-none shadow-sm hover:shadow-md hover:border-indigo-300',
                            gridTypeFilter !== 'ALL' && (q.type || '').toUpperCase() !== gridTypeFilter
                                ? 'opacity-30'
                                : '',
                            isSelected(q.id)
                                ? 'border-rose-400 ring-2 ring-rose-500/20 bg-rose-50/20'
                                : 'border-slate-200'
                        ]"
                    >
                        <!-- Bagian Atas Kartu: Grip + Checkbox + Nomor Urut + Tipe -->
                        <div>
                            <div class="flex items-center justify-between gap-1.5 mb-2">
                                <div class="flex items-center gap-1.5">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5 text-slate-300 group-hover:text-indigo-500 transition shrink-0" viewBox="0 0 20 20" fill="currentColor">
                                        <path d="M7 2a2 2 0 10.001 4.001A2 2 0 007 2zm0 6a2 2 0 10.001 4.001A2 2 0 007 8zm0 6a2 2 0 10.001 4.001A2 2 0 007 14zm6-8a2 2 0 10-.001-4.001A2 2 0 0013 6zm0 2a2 2 0 10.001 4.001A2 2 0 0013 8zm0 6a2 2 0 10.001 4.001A2 2 0 0013 14z" />
                                    </svg>

                                    <!-- Checkbox Hapus Kolektif di Samping Nomor Soal -->
                                    <input
                                        type="checkbox"
                                        :checked="isSelected(q.id)"
                                        @change="toggleSelectQuestion(q.id)"
                                        @click.stop
                                        @mousedown.stop
                                        title="Pilih soal untuk hapus kolektif"
                                        class="w-3.5 h-3.5 shrink-0 rounded border-slate-300 text-rose-600 focus:ring-rose-500 cursor-pointer"
                                    />

                                    <span
                                        @click.stop="toggleSelectQuestion(q.id)"
                                        @mousedown.stop
                                        :class="[
                                            'inline-flex items-center justify-center h-6 min-w-[1.85rem] px-1.5 rounded-lg text-[11px] font-black cursor-pointer transition',
                                            isSelected(q.id)
                                                ? 'bg-rose-600 text-white'
                                                : 'bg-slate-900 text-white'
                                        ]"
                                    >
                                        #{{ index + 1 }}
                                    </span>
                                </div>

                                <span
                                    :class="[
                                        'text-[10px] font-extrabold px-2 py-0.5 rounded-md border uppercase tracking-wide',
                                        getTypeBadgeClass(q.type)
                                    ]"
                                >
                                    {{ q.type }}
                                </span>
                            </div>

                            <!-- Sub Kategori / Materi -->
                            <div class="text-[10px] font-semibold text-slate-400 truncate mb-1.5" :title="q.sub_category || 'Umum'">
                                {{ q.sub_category || 'Umum' }}
                            </div>

                            <!-- Cuplikan Isi Soal -->
                            <p class="text-xs text-slate-700 font-medium line-clamp-2 leading-relaxed min-h-[2.4rem]">
                                {{ getPlainSnippet(q.content) || (q.image || hasInlineImage(q.content) ? '[Soal Berbasis Gambar]' : '(Teks kosong)') }}
                            </p>
                        </div>

                        <!-- Bagian Bawah Kartu: Status Gambar/Kunci + Tombol Edit & Hapus -->
                        <div class="mt-3 pt-2.5 border-t border-slate-100 flex items-center justify-between gap-1">
                            <div class="flex items-center gap-1 min-w-0">
                                <span
                                    v-if="q.image || hasInlineImage(q.content)"
                                    class="px-1.5 py-0.5 rounded bg-purple-50 text-purple-700 border border-purple-200 text-[9px] font-bold shrink-0"
                                    title="Soal memiliki gambar"
                                >
                                    IMG
                                </span>

                                <span
                                    v-if="!isSKB && q.type === 'TKP'"
                                    :class="[
                                        'px-1.5 py-0.5 rounded text-[9px] font-bold truncate',
                                        hasValidKey(q) ? 'bg-amber-50 text-amber-700' : 'bg-rose-50 text-rose-600'
                                    ]"
                                >
                                    {{ hasValidKey(q) ? 'Skor TKP' : 'Kosong' }}
                                </span>
                                <span
                                    v-else
                                    :class="[
                                        'px-1.5 py-0.5 rounded text-[9px] font-bold truncate',
                                        q.correct_answer ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-600'
                                    ]"
                                >
                                    {{ q.correct_answer ? `Kunci: ${q.correct_answer}` : 'No Kunci' }}
                                </span>
                            </div>

                            <div class="flex items-center gap-0.5 shrink-0">
                                <button
                                    type="button"
                                    @click.stop="openEditModal(q)"
                                    @mousedown.stop
                                    title="Edit soal"
                                    class="p-1.5 text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 rounded-lg transition"
                                >
                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.2 3a2.8 2.8 0 10-4 4L4 14.8V18h3.2l7.2-7.2a2.8 2.8 0 000-4z"/>
                                    </svg>
                                </button>
                                <button
                                    type="button"
                                    @click.stop="deleteQuestion(q.id)"
                                    @mousedown.stop
                                    title="Hapus soal"
                                    class="p-1.5 text-slate-400 hover:text-red-600 hover:bg-red-50 rounded-lg transition"
                                >
                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 6h18M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/>
                                    </svg>
                                </button>
                            </div>
                        </div>
                    </div>
                </template>
            </draggable>
        </div>

        <Teleport to="body">
            <!-- MODAL TAMBAH/EDIT SOAL -->
            <div v-if="isModalOpen" class="fixed inset-0 z-[9999] flex items-center justify-center p-4 sm:p-6 lg:pl-[17rem]">
                <div class="absolute inset-0 bg-slate-900/60 backdrop-blur-sm" @click="closeModal"></div>
                
                <div class="relative bg-white w-full max-w-4xl rounded-2xl shadow-2xl flex flex-col max-h-[95vh] sm:max-h-[90vh] animate-in zoom-in-95 duration-200">
                    <div class="px-6 py-4 border-b border-slate-100 flex justify-between items-center bg-slate-50/80 rounded-t-2xl">
                        <h3 class="font-bold text-slate-900">{{ form.id ? 'Edit Soal' : 'Tambah Soal Baru' }}</h3>
                        <button @click="closeModal" class="text-slate-400 hover:text-slate-600 transition-colors">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd" /></svg>
                        </button>
                    </div>
                    
                    <form @submit.prevent="submit" class="flex-1 overflow-y-auto p-4 sm:p-6 space-y-6 custom-scrollbar">
                        
                        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6">
                            
                            <!-- Tipe Soal -->
                            <div class="col-span-1">
                                <div v-if="!isSKB">
                                    <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Tipe</label>
                                    <select v-model="form.type" class="w-full border-slate-200 rounded-xl bg-slate-50 text-sm focus:ring-indigo-500">
                                        <option value="TWK">TWK</option>
                                        <option value="TIU">TIU</option>
                                        <option value="TKP">TKP</option>
                                    </select>
                                </div>
                                <div v-else>
                                    <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Tipe</label>
                                    <input type="text" disabled value="SKB" class="w-full px-4 py-2 border border-slate-200 bg-slate-100 rounded-xl text-sm font-bold text-slate-500">
                                </div>
                            </div>
                            
                            <!-- Materi Soal Dinamis -->
                            <div class="col-span-1">
                                <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Materi Soal</label>
                                
                                <!-- Select untuk SKD -->
                                <select v-if="!isSKB" v-model="form.sub_category" class="w-full border-slate-200 rounded-xl bg-slate-50 text-sm focus:ring-indigo-500">
                                    <option v-for="materi in currentMateriList" :key="materi" :value="materi">{{ materi }}</option>
                                </select>
                                
                                <!-- Input Teks Bebas untuk SKB -->
                                <input v-else v-model="form.sub_category" type="text" placeholder="Misal: Hukum, Medis..." class="w-full border-slate-200 rounded-xl bg-slate-50 text-sm focus:ring-indigo-500">
                            </div>

                            <!-- Gambar Utama Soal (Opsional) -->
                            <div class="col-span-1 md:col-span-2">
                                <div class="flex items-center justify-between mb-2">
                                    <label class="block text-xs font-bold text-slate-500 uppercase">Gambar Header Soal (Opsional)</label>
                                    <button
                                        v-if="imagePreviews.question || (form.id && existingImages.question)"
                                        type="button"
                                        @click="removeQuestionHeaderImage"
                                        class="inline-flex items-center gap-1 px-2.5 py-0.5 bg-rose-50 hover:bg-rose-100 text-rose-600 border border-rose-200 rounded-md text-[11px] font-semibold transition"
                                    >
                                        <svg xmlns="http://www.w3.org/2000/svg" class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                        </svg>
                                        Hapus Gambar
                                    </button>
                                </div>
                                
                                <div v-if="imagePreviews.question" class="mb-3 relative inline-block group">
                                    <img :src="imagePreviews.question" class="h-20 rounded-lg border border-indigo-200 object-contain shadow-sm bg-indigo-50" />
                                    <button
                                        type="button"
                                        @click="removeQuestionHeaderImage"
                                        title="Hapus gambar"
                                        class="absolute -top-2 -right-2 w-5 h-5 rounded-full bg-rose-600 text-white flex items-center justify-center text-xs font-bold shadow hover:bg-rose-700 transition"
                                    >
                                        &times;
                                    </button>
                                </div>
                                <div v-else-if="form.id && existingImages.question" class="mb-3 relative inline-block group">
                                    <img :src="`/storage/${existingImages.question}`" class="h-20 rounded-lg border border-slate-200 object-contain shadow-sm bg-white" />
                                    <button
                                        type="button"
                                        @click="removeQuestionHeaderImage"
                                        title="Hapus gambar"
                                        class="absolute -top-2 -right-2 w-5 h-5 rounded-full bg-rose-600 text-white flex items-center justify-center text-xs font-bold shadow hover:bg-rose-700 transition"
                                    >
                                        &times;
                                    </button>
                                </div>

                                <input
                                    ref="questionImageInput"
                                    type="file"
                                    @change="e => handleImagePreview(e, 'question')"
                                    accept="image/*"
                                    class="w-full text-xs text-slate-500 file:mr-4 file:py-1.5 file:px-4 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100 transition-colors"
                                />
                            </div>
                        </div>

                        <!-- KOLOM PERTANYAAN ALA MICROSOFT WORD -->
                        <div>
                            <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                                <label class="block text-xs font-bold text-slate-500 uppercase">Pertanyaan</label>
                                <div class="flex items-center gap-2">
                                    <span v-if="uploadingInline.question" class="text-[11px] font-semibold text-indigo-600 animate-pulse">
                                        Mengunggah gambar...
                                    </span>
                                    <button
                                        type="button"
                                        @click="questionInlineImageInput?.click()"
                                        :disabled="uploadingInline.question"
                                        class="inline-flex items-center gap-1.5 px-3 py-1 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 rounded-lg text-xs font-semibold transition disabled:opacity-50"
                                    >
                                        <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                        </svg>
                                        Sisipkan Gambar di Teks
                                    </button>
                                </div>
                            </div>

                            <!-- Input File Tersembunyi untuk Insert Gambar Inline Pertanyaan -->
                            <input
                                ref="questionInlineImageInput"
                                type="file"
                                accept="image/png,image/jpeg,image/jpg,image/gif,image/webp"
                                class="hidden"
                                @change="e => handleInlineImageFileChange('question', e)"
                            />

                            <!-- Panel Pengaturan Gambar Ala Word (Muncul saat gambar di dalam soal diklik) -->
                            <div
                                v-if="selectedImgState.question.active"
                                class="mb-2 px-3 py-2 bg-indigo-50 border border-indigo-200 rounded-xl flex flex-wrap items-center gap-2 text-xs text-indigo-900"
                            >
                                <span class="font-bold">Ukuran Gambar:</span>
                                <button
                                    v-for="size in ['25%', '50%', '75%', '100%']"
                                    :key="size"
                                    type="button"
                                    @click="setSelectedImgWidth('question', size)"
                                    :class="[
                                        'px-2 py-0.5 rounded border font-semibold transition',
                                        selectedImgState.question.width === size
                                            ? 'bg-indigo-600 text-white border-indigo-600'
                                            : 'bg-white border-indigo-200 hover:bg-indigo-100'
                                    ]"
                                >
                                    {{ size }}
                                </button>

                                <span class="h-4 w-px bg-indigo-200 mx-1"></span>
                                <span class="font-bold">Posisi:</span>
                                <button
                                    type="button"
                                    @click="setSelectedImgAlign('question', 'left')"
                                    class="px-2 py-0.5 rounded border bg-white border-indigo-200 hover:bg-indigo-100 font-semibold transition"
                                >
                                    Kiri
                                </button>
                                <button
                                    type="button"
                                    @click="setSelectedImgAlign('question', 'center')"
                                    class="px-2 py-0.5 rounded border bg-white border-indigo-200 hover:bg-indigo-100 font-semibold transition"
                                >
                                    Tengah
                                </button>
                                <button
                                    type="button"
                                    @click="setSelectedImgAlign('question', 'right')"
                                    class="px-2 py-0.5 rounded border bg-white border-indigo-200 hover:bg-indigo-100 font-semibold transition"
                                >
                                    Kanan
                                </button>

                                <button
                                    type="button"
                                    @click="removeSelectedImg('question')"
                                    class="ml-auto px-2.5 py-0.5 rounded bg-rose-100 text-rose-700 hover:bg-rose-200 font-semibold transition"
                                >
                                    Hapus Gambar
                                </button>
                            </div>

                            <div class="bg-white rounded-xl border border-slate-200 overflow-hidden shadow-sm word-like-editor">
                                <QuillEditor 
                                    theme="snow" 
                                    :toolbar="[
                                        ['bold', 'italic', 'underline', 'strike'],
                                        [{ 'script': 'sub'}, { 'script': 'super' }],
                                        [{ 'list': 'ordered'}, { 'list': 'bullet' }],
                                        [{ 'align': [] }],
                                        ['image', 'formula'],
                                        ['clean']
                                    ]"
                                    v-model:content="form.content" 
                                    contentType="html"
                                    class="min-h-[160px] text-sm"
                                    placeholder="Ketik soal, rumus, klik ikon gambar, atau langsung Paste (Ctrl+V) gambar dari Word di sini..."
                                    @ready="onQuestionEditorReady"
                                />
                            </div>
                            <p class="text-[11px] text-slate-400 mt-1.5">
                                Tips: Anda bisa menekan <strong>Ctrl+V</strong> langsung untuk menempelkan gambar dari Microsoft Word / Screenshot, lalu klik gambarnya untuk mengatur ukuran & posisi.
                            </p>
                            <div v-if="form.errors.content" class="text-red-500 text-[10px] mt-1">{{ form.errors.content }}</div>
                        </div>

                        <div class="space-y-4">
                            <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Pilihan Jawaban</label>
                            
                            <div v-for="opt in ['a', 'b', 'c', 'd', 'e']" :key="opt" class="flex flex-col lg:flex-row gap-5 p-4 bg-slate-50 border border-slate-100 rounded-xl shadow-sm">
                                
                                <div class="flex-1 flex flex-col gap-2 min-w-0">
                                    <div class="flex items-center gap-3">
                                        <div class="w-8 h-8 shrink-0 bg-white rounded-lg flex items-center justify-center font-bold text-xs text-slate-500 shadow-sm">{{ opt.toUpperCase() }}</div>
                                        <div class="text-[10px] font-bold text-slate-400 uppercase tracking-wider">Teks / Rumus Pilihan {{ opt.toUpperCase() }}</div>
                                    </div>
                                    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden w-full shadow-sm option-editor">
                                        <QuillEditor 
                                            theme="snow" 
                                            :toolbar="[
                                                ['bold', 'italic'],
                                                [{ 'script': 'sub'}, { 'script': 'super' }],
                                                ['formula'],
                                                ['clean']
                                            ]"
                                            v-model:content="form.options[opt]" 
                                            contentType="html"
                                            class="min-h-[60px] text-sm"
                                            :placeholder="`Isi pilihan ${opt.toUpperCase()}...`"
                                        />
                                    </div>
                                </div>

                                <div class="w-full lg:w-48 shrink-0 flex flex-col gap-3 justify-start pt-3 lg:pt-0 border-t lg:border-t-0 lg:border-l border-slate-200 lg:pl-5 mt-2 lg:mt-0">
                                    
                                    <!-- Logika Tampilnya Input Poin TKP -->
                                    <div v-if="!isSKB && form.type === 'TKP'">
                                        <label class="block text-[10px] font-bold text-slate-400 uppercase mb-1">Poin TKP</label>
                                        <input v-model="form.tkp_scores[opt]" type="number" placeholder="1 - 5" class="w-full border-slate-200 rounded-lg text-sm text-center focus:ring-indigo-500" />
                                    </div>
                                    
                                    <!-- Logika Tampilnya Radio Kunci Jawaban Benar -->
                                    <div v-if="isSKB || form.type !== 'TKP'">
                                        <label class="block text-[10px] font-bold text-slate-400 uppercase mb-1">Kunci Jawaban?</label>
                                        <label class="flex items-center gap-2 cursor-pointer bg-white border border-slate-200 px-3 py-2 rounded-lg hover:bg-indigo-50 transition w-full shadow-sm">
                                            <input type="radio" :value="opt.toUpperCase()" v-model="form.correct_answer" class="text-indigo-600 focus:ring-indigo-500 shrink-0" required />
                                            <span class="text-xs font-semibold text-slate-600">Jawaban Benar</span>
                                        </label>
                                    </div>

                                    <div>
                                        <label class="block text-[10px] font-bold text-slate-400 uppercase mb-1">Gambar (Opsional)</label>
                                        
                                        <div v-if="imagePreviews.options[opt]" class="mb-2">
                                            <img :src="imagePreviews.options[opt]" class="h-12 rounded border border-indigo-200 object-contain shadow-sm bg-indigo-50" />
                                        </div>
                                        <div v-else-if="form.id && existingImages.options && existingImages.options[opt]" class="mb-2">
                                            <img :src="`/storage/${existingImages.options[opt]}`" class="h-12 rounded border border-slate-200 object-contain shadow-sm bg-white" />
                                        </div>

                                        <input type="file" @change="e => handleImagePreview(e, 'option', opt)" accept="image/*" class="w-full text-[10px] text-slate-500 file:mr-2 file:py-1 file:px-2 file:rounded file:border-0 file:text-[10px] file:font-semibold file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100 transition-colors" />
                                    </div>
                                </div>

                            </div>
                        </div>

                        <!-- KOLOM PEMBAHASAN LENGKAP ALA MICROSOFT WORD -->
                        <div>
                            <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                                <label class="block text-xs font-bold text-slate-500 uppercase">Pembahasan Lengkap</label>
                                <div class="flex items-center gap-2">
                                    <span v-if="uploadingInline.explanation" class="text-[11px] font-semibold text-indigo-600 animate-pulse">
                                        Mengunggah gambar...
                                    </span>
                                    <button
                                        type="button"
                                        @click="explanationInlineImageInput?.click()"
                                        :disabled="uploadingInline.explanation"
                                        class="inline-flex items-center gap-1.5 px-3 py-1 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 rounded-lg text-xs font-semibold transition disabled:opacity-50"
                                    >
                                        <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                        </svg>
                                        Sisipkan Gambar di Pembahasan
                                    </button>
                                </div>
                            </div>

                            <!-- Input File Tersembunyi untuk Insert Gambar Inline Pembahasan -->
                            <input
                                ref="explanationInlineImageInput"
                                type="file"
                                accept="image/png,image/jpeg,image/jpg,image/gif,image/webp"
                                class="hidden"
                                @change="e => handleInlineImageFileChange('explanation', e)"
                            />

                            <!-- Panel Pengaturan Gambar Ala Word (Muncul saat gambar di dalam pembahasan diklik) -->
                            <div
                                v-if="selectedImgState.explanation.active"
                                class="mb-2 px-3 py-2 bg-indigo-50 border border-indigo-200 rounded-xl flex flex-wrap items-center gap-2 text-xs text-indigo-900"
                            >
                                <span class="font-bold">Ukuran Gambar:</span>
                                <button
                                    v-for="size in ['25%', '50%', '75%', '100%']"
                                    :key="size"
                                    type="button"
                                    @click="setSelectedImgWidth('explanation', size)"
                                    :class="[
                                        'px-2 py-0.5 rounded border font-semibold transition',
                                        selectedImgState.explanation.width === size
                                            ? 'bg-indigo-600 text-white border-indigo-600'
                                            : 'bg-white border-indigo-200 hover:bg-indigo-100'
                                    ]"
                                >
                                    {{ size }}
                                </button>

                                <span class="h-4 w-px bg-indigo-200 mx-1"></span>
                                <span class="font-bold">Posisi:</span>
                                <button
                                    type="button"
                                    @click="setSelectedImgAlign('explanation', 'left')"
                                    class="px-2 py-0.5 rounded border bg-white border-indigo-200 hover:bg-indigo-100 font-semibold transition"
                                >
                                    Kiri
                                </button>
                                <button
                                    type="button"
                                    @click="setSelectedImgAlign('explanation', 'center')"
                                    class="px-2 py-0.5 rounded border bg-white border-indigo-200 hover:bg-indigo-100 font-semibold transition"
                                >
                                    Tengah
                                </button>
                                <button
                                    type="button"
                                    @click="setSelectedImgAlign('explanation', 'right')"
                                    class="px-2 py-0.5 rounded border bg-white border-indigo-200 hover:bg-indigo-100 font-semibold transition"
                                >
                                    Kanan
                                </button>

                                <button
                                    type="button"
                                    @click="removeSelectedImg('explanation')"
                                    class="ml-auto px-2.5 py-0.5 rounded bg-rose-100 text-rose-700 hover:bg-rose-200 font-semibold transition"
                                >
                                    Hapus Gambar
                                </button>
                            </div>

                            <div class="bg-white rounded-xl border border-slate-200 overflow-hidden shadow-sm word-like-editor">
                                <QuillEditor 
                                    theme="snow" 
                                    :toolbar="[
                                        ['bold', 'italic', 'underline', 'strike'],
                                        [{ 'script': 'sub'}, { 'script': 'super' }],
                                        [{ 'list': 'ordered'}, { 'list': 'bullet' }],
                                        [{ 'align': [] }],
                                        ['image', 'formula'],
                                        ['clean']
                                    ]"
                                    v-model:content="form.explanation" 
                                    contentType="html"
                                    class="min-h-[160px] text-sm"
                                    placeholder="Ketik pembahasan, rumus, klik ikon gambar, atau langsung Paste (Ctrl+V) gambar dari Word di sini..."
                                    @ready="onExplanationEditorReady"
                                />
                            </div>
                            <p class="text-[11px] text-slate-400 mt-1.5">
                                Tips: Anda juga bisa menekan <strong>Ctrl+V</strong> langsung untuk menempelkan gambar pembahasan, lalu klik gambarnya untuk mengatur ukuran & posisi.
                            </p>
                            <div v-if="form.errors.explanation" class="text-red-500 text-[10px] mt-1">{{ form.errors.explanation }}</div>
                        </div>
                    </form>

                    <div class="px-6 py-4 border-t border-slate-100 bg-slate-50/80 rounded-b-2xl flex justify-end gap-3 shrink-0">
                        <button type="button" @click="closeModal" class="px-5 py-2 text-slate-600 font-semibold text-sm hover:bg-slate-200 rounded-xl transition-colors">Batal</button>
                        <button @click="submit" :disabled="form.processing || uploadingInline.question || uploadingInline.explanation" class="px-6 py-2 bg-indigo-600 text-white rounded-xl font-semibold text-sm hover:bg-indigo-700 transition shadow-sm disabled:opacity-50">
                            {{ form.id ? 'Simpan Perubahan' : 'Tambah Soal' }}
                        </button>
                    </div>
                </div>
            </div>

            <!-- MODAL KELOLA PESERTA BOT -->
            <div v-if="isManageDummyModalOpen" class="fixed inset-0 z-[9999] flex items-center justify-center p-4 lg:pl-[17rem]">
                <div class="absolute inset-0 bg-slate-900/60 backdrop-blur-sm" @click="isManageDummyModalOpen = false"></div>
                
                <div class="relative bg-white w-full max-w-2xl rounded-3xl shadow-2xl flex flex-col max-h-[85vh] p-6 animate-in zoom-in-95 duration-200 z-10">
                    <div class="flex justify-between items-center mb-4 border-b border-slate-100 pb-4">
                        <div>
                            <h3 class="text-lg font-bold text-slate-900">Daftar Peserta Bot</h3>
                            <p class="text-xs text-slate-500">Terdapat <strong>{{ dummyList.length }}</strong> peserta fiktif di Tryout ini.</p>
                        </div>
                        <button @click="isManageDummyModalOpen = false" class="text-slate-400 hover:text-slate-600 bg-slate-100 hover:bg-slate-200 rounded-full p-1.5 transition">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd" /></svg>
                        </button>
                    </div>

                    <div v-if="isFetchingDummies" class="flex-1 flex justify-center items-center py-10">
                        <span class="animate-spin w-8 h-8 border-4 border-purple-500 border-t-transparent rounded-full"></span>
                    </div>

                    <div v-else class="flex-1 overflow-y-auto custom-scrollbar border border-slate-200 rounded-xl">
                        <table class="w-full text-left border-collapse">
                            <thead class="bg-slate-50 sticky top-0 z-10">
                                <tr>
                                    <th class="p-3 text-[11px] font-bold text-slate-500 uppercase tracking-wider border-b border-slate-200">Nama Bot</th>
                                    <th class="p-3 text-[11px] font-bold text-slate-500 uppercase tracking-wider border-b border-slate-200">Instansi</th>
                                    <th class="p-3 text-[11px] font-bold text-slate-500 uppercase tracking-wider border-b border-slate-200 text-center">Skor Total</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr v-for="bot in dummyList" :key="bot.id" class="hover:bg-slate-50 transition">
                                    <td class="p-3">
                                        <p class="text-xs font-bold text-slate-800">{{ bot.name }}</p>
                                        <p class="text-[10px] text-slate-400">{{ bot.email }}</p>
                                    </td>
                                    <td class="p-3 text-xs text-slate-600 truncate max-w-[200px]">{{ bot.agency_name }}</td>
                                    <td class="p-3 text-center">
                                        <span class="px-2 py-1 bg-emerald-50 text-emerald-600 font-bold rounded-lg text-xs">{{ bot.total_score }}</span>
                                    </td>
                                </tr>
                                <tr v-if="dummyList.length === 0">
                                    <td colspan="3" class="p-8 text-center text-slate-400 text-sm font-medium">Belum ada peserta bot di Tryout ini.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-4 pt-4 border-t border-slate-100 flex justify-between items-center">
                        <button v-if="dummyList.length > 0" @click="clearAllDummies" class="px-4 py-2 bg-rose-50 text-rose-600 hover:bg-rose-100 hover:text-rose-700 font-bold text-xs rounded-xl transition">
                            🗑️ Bersihkan Semua Bot
                        </button>
                        <div v-else></div>
                    </div>
                </div>
            </div>

            <!-- MODAL GENERATE BOT/DUMMIES -->
            <div v-if="isDummyModalOpen" class="fixed inset-0 z-[9999] flex items-center justify-center p-4 lg:pl-[17rem]">
                <div class="absolute inset-0 bg-slate-900/60 backdrop-blur-sm" @click="isDummyModalOpen = false"></div>
                
                <div class="relative bg-white w-full max-w-sm rounded-3xl shadow-2xl flex flex-col p-6 animate-in zoom-in-95 duration-200 z-10">
                    <div class="w-14 h-14 bg-purple-100 text-purple-600 rounded-full flex items-center justify-center text-2xl mx-auto mb-4 border-4 border-white shadow-sm">
                        🤖
                    </div>
                    <h3 class="text-[17px] font-bold text-slate-900 text-center mb-1">Generate Peserta Bot</h3>
                    <p class="text-[12px] text-slate-500 text-center mb-6 px-2">
                        Penuhi papan peringkat nasional dan instansi dengan peserta fiktif agar terlihat ramai.
                    </p>
                    
                    <form @submit.prevent="submitDummies">
                        <label class="block text-[11px] font-bold text-slate-700 uppercase tracking-widest text-center mb-2">Jumlah Bot</label>
                        <input 
                            v-model="dummyForm.amount" 
                            type="number" 
                            min="1" 
                            max="500" 
                            class="w-3/4 mx-auto block border-slate-200 rounded-xl text-center text-xl font-black text-slate-800 focus:ring-purple-500 mb-2 py-3 shadow-inner bg-slate-50"
                        />
                        <p v-if="dummyForm.errors.amount" class="text-[10px] text-red-500 mb-4 text-center">{{ dummyForm.errors.amount }}</p>
                        
                        <div class="flex gap-3 mt-6">
                            <button type="button" @click="isDummyModalOpen = false" class="flex-1 py-3 bg-slate-100 hover:bg-slate-200 text-slate-600 rounded-xl text-[13px] font-bold transition-colors active:scale-95">Batal</button>
                            <button type="submit" :disabled="dummyForm.processing" class="flex-[1.5] py-3 bg-purple-600 hover:bg-purple-700 text-white rounded-xl text-[13px] font-bold transition-colors active:scale-95 flex justify-center items-center shadow-md shadow-purple-500/30">
                                <span v-if="dummyForm.processing" class="animate-spin w-4 h-4 border-2 border-white/30 border-t-white rounded-full"></span>
                                <span v-else>🚀 Eksekusi</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>
    </AuthenticatedLayout>
</template>

<style scoped>
/* Preview ringkas 1 baris pada daftar soal */
.html-content-preview :deep(p) { margin: 0; display: inline; }
.html-content-preview :deep(img) {
    max-height: 24px; width: auto; border-radius: 4px;
    display: inline-block; vertical-align: middle; margin: 0 4px;
}

/* Efek visual saat kartu di Grid ditarik */
.grid-drag-ghost {
    opacity: 0.35;
    border: 2px dashed #6366f1 !important;
    background-color: #eef2ff !important;
}
.grid-drag-chosen {
    box-shadow: 0 12px 24px -6px rgba(79, 70, 229, 0.25);
    border-color: #6366f1 !important;
}

/* Tampilan penuh saat soal dibuka (accordion) */
.html-content :deep(p) { margin-bottom: 0.5rem; }
.html-content :deep(ul) { list-style-type: disc; padding-left: 1.5rem; margin-bottom: 0.5rem; }
.html-content :deep(ol) { list-style-type: decimal; padding-left: 1.5rem; margin-bottom: 0.5rem; }
.html-content :deep(img) {
    max-width: 100%;
    height: auto;
    border-radius: 8px;
}

:deep(.ql-toolbar) {
    border: none !important; border-bottom: 1px solid #e2e8f0 !important;
    background-color: #f8fafc; flex-wrap: wrap; display: flex;
}
:deep(.ql-container) { border: none !important; font-family: inherit; }
:deep(.ql-editor) { min-height: 120px; word-break: break-word; }

/* Tinggi khusus editor pertanyaan & pembahasan ala Word */
.word-like-editor :deep(.ql-editor) {
    min-height: 180px !important;
    line-height: 1.6;
}
.word-like-editor :deep(.ql-editor img) {
    cursor: pointer;
    transition: outline 0.15s ease;
}
.word-like-editor :deep(.ql-editor img:hover) {
    outline: 2px dashed #6366f1;
    outline-offset: 2px;
}

/* Tinggi khusus editor pilihan jawaban */
.option-editor :deep(.ql-editor) { min-height: 60px !important; }

.custom-scrollbar::-webkit-scrollbar { width: 6px; }
.custom-scrollbar::-webkit-scrollbar-track { background: transparent; }
.custom-scrollbar::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 10px; }
</style>