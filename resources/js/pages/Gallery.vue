<script setup lang="ts">
import { Head, InfiniteScroll, Link, router } from '@inertiajs/vue3';
import {
    Check,
    Heart,
    ImageOff,
    Search,
    Sparkles,
    Trash2,
    X,
} from '@lucide/vue';
import { onKeyStroke } from '@vueuse/core';
import { computed, reactive, ref, watch } from 'vue';
import ImageViewer from '@/components/images/ImageViewer.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { requestGeneration } from '@/lib/generate';
import { dashboard, gallery } from '@/routes';
import { destroyMany } from '@/routes/images';
import type { ImageItem, PromptPreset } from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Galería', href: gallery() }],
    },
});

const props = defineProps<{
    images: { data: ImageItem[] };
    filters: { q: string; favoritas: boolean };
    total: number;
    can_edit: boolean;
}>();

const search = ref(props.filters.q);
const viewing = ref<string | null>(null);

// Las listas de scroll infinito se van sumando en el cliente: los cambios
// (favorita, borrada) se aplican acá en vez de recargar todo.
const removed = reactive(new Set<string>());
const favorites = reactive(new Map<string, boolean>());

const items = computed<ImageItem[]>(() =>
    props.images.data
        .filter((image) => !removed.has(image.id))
        .map((image) =>
            favorites.has(image.id)
                ? { ...image, favorite: favorites.get(image.id)! }
                : image,
        )
        .filter((image) => !props.filters.favoritas || image.favorite),
);

function apply(params: { q?: string; favoritas?: boolean }): void {
    const q = params.q ?? search.value;
    const favoritas = params.favoritas ?? props.filters.favoritas;

    router.get(
        gallery().url,
        { ...(q ? { q } : {}), ...(favoritas ? { favoritas: 1 } : {}) },
        {
            preserveState: true,
            preserveScroll: false,
            replace: true,
            reset: ['images'],
            onSuccess: () => {
                removed.clear();
                favorites.clear();
                selected.clear();
            },
        },
    );
}

// Selección múltiple: en ese modo tocar una imagen la marca en vez de abrirla.
const selecting = ref(false);
const selected = reactive(new Set<string>());
const confirmingDelete = ref(false);
const deleting = ref(false);

const allSelected = computed(
    () =>
        items.value.length > 0 &&
        items.value.every((image) => selected.has(image.id)),
);

function startSelecting(): void {
    selecting.value = true;
    viewing.value = null;
}

function stopSelecting(): void {
    selecting.value = false;
    selected.clear();
    confirmingDelete.value = false;
}

function toggle(image: ImageItem): void {
    if (selected.has(image.id)) {
        selected.delete(image.id);
    } else {
        selected.add(image.id);
    }

    confirmingDelete.value = false;
}

function toggleAll(): void {
    if (allSelected.value) {
        selected.clear();
    } else {
        items.value.forEach((image) => selected.add(image.id));
    }

    confirmingDelete.value = false;
}

function open(image: ImageItem): void {
    if (selecting.value) {
        toggle(image);
    } else {
        viewing.value = image.id;
    }
}

function removeSelected(): void {
    if (!selected.size || deleting.value) {
        return;
    }

    if (!confirmingDelete.value) {
        confirmingDelete.value = true;

        return;
    }

    const ids = [...selected];
    deleting.value = true;
    router.delete(destroyMany().url, {
        data: { ids },
        preserveScroll: true,
        preserveState: true,
        only: ['total'],
        onSuccess: () => {
            ids.forEach((id) => removed.add(id));
            stopSelecting();
        },
        onFinish: () => {
            deleting.value = false;
            confirmingDelete.value = false;
        },
    });
}

onKeyStroke('Escape', () => {
    if (selecting.value && viewing.value === null) {
        stopSelecting();
    }
});

let debounce: ReturnType<typeof setTimeout> | undefined;
watch(search, (value) => {
    clearTimeout(debounce);
    debounce = setTimeout(() => {
        if (value.trim() !== props.filters.q) {
            apply({ q: value.trim() });
        }
    }, 350);
});

function reuse(preset: PromptPreset): void {
    router.visit(
        dashboard({
            query: {
                prompt: preset.prompt,
                ...(preset.aspect ? { aspect: preset.aspect } : {}),
                ...(preset.seed != null ? { seed: preset.seed } : {}),
                // Una edición vuelve con su modelo y sus imágenes de entrada.
                ...(preset.attachments?.length
                    ? {
                          modelo: preset.model ?? '',
                          adjuntos: preset.attachments
                              .map((a) => a.id)
                              .join(','),
                      }
                    : {}),
            },
        }).url,
    );
}

function vary(image: ImageItem): void {
    requestGeneration({
        prompt: image.prompt,
        model: image.model,
        aspect: image.aspect,
        width: image.width,
        height: image.height,
        attachment_ids: image.attachments.map((a) => a.id),
        // La variante va a la conversación donde nació la imagen.
        conversation_id: image.conversation_id,
    });
}

/** "Editar esta imagen": al estudio, con la imagen cargada en la barra. */
function edit(image: ImageItem): void {
    router.visit(dashboard({ query: { editar: image.id } }).url);
}
</script>

<template>
    <Head title="Galería" />

    <div class="flex flex-1 flex-col gap-4 px-3 py-4 sm:px-4">
        <div
            v-if="selecting"
            class="sticky top-0 z-10 -mx-3 -my-1 flex flex-wrap items-center gap-2 border-b bg-background/95 px-3 py-2 backdrop-blur sm:-mx-4 sm:px-4"
            data-test="selection-bar"
        >
            <Button
                variant="ghost"
                size="icon"
                aria-label="Cancelar selección"
                data-test="selection-cancel"
                @click="stopSelecting"
            >
                <X />
            </Button>
            <span class="text-sm font-medium" aria-live="polite">
                {{
                    selected.size === 0
                        ? 'Tocá las imágenes para elegirlas'
                        : selected.size === 1
                          ? '1 seleccionada'
                          : `${selected.size} seleccionadas`
                }}
            </span>
            <div class="ml-auto flex items-center gap-2">
                <Button
                    variant="outline"
                    size="sm"
                    data-test="selection-all"
                    @click="toggleAll"
                >
                    {{ allSelected ? 'Ninguna' : 'Todas' }}
                </Button>
                <Button
                    :variant="confirmingDelete ? 'destructive' : 'outline'"
                    size="sm"
                    :disabled="!selected.size || deleting"
                    data-test="selection-delete"
                    @click="removeSelected"
                >
                    <Spinner v-if="deleting" />
                    <Trash2 v-else />
                    {{
                        confirmingDelete
                            ? `¿Eliminar ${selected.size}?`
                            : 'Eliminar'
                    }}
                </Button>
            </div>
        </div>

        <div v-else class="flex flex-wrap items-center gap-2">
            <div class="relative min-w-0 flex-1 sm:max-w-sm">
                <Search
                    class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="search"
                    type="search"
                    placeholder="Buscar por prompt…"
                    class="pl-8"
                    aria-label="Buscar por prompt"
                    data-test="gallery-search"
                />
            </div>
            <Button
                :variant="filters.favoritas ? 'default' : 'outline'"
                :aria-pressed="filters.favoritas"
                data-test="favorites-filter"
                @click="apply({ favoritas: !filters.favoritas })"
            >
                <Heart :class="filters.favoritas && 'fill-current'" />
                Favoritas
            </Button>
            <Button
                v-if="items.length"
                variant="outline"
                data-test="selection-start"
                @click="startSelecting"
            >
                <Check />
                Seleccionar
            </Button>
            <span class="ml-auto text-xs text-muted-foreground">
                {{ total }} {{ total === 1 ? 'imagen' : 'imágenes' }}
            </span>
        </div>

        <InfiniteScroll
            v-if="items.length"
            data="images"
            :buffer="600"
            class="grid grid-cols-2 gap-2 sm:grid-cols-3 sm:gap-3 lg:grid-cols-4 xl:grid-cols-5"
            data-test="gallery-grid"
        >
            <button
                v-for="image in items"
                :key="image.id"
                type="button"
                class="group relative aspect-square overflow-hidden rounded-lg border bg-muted/40 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                :class="
                    selected.has(image.id) &&
                    'ring-2 ring-primary ring-offset-2 ring-offset-background'
                "
                :aria-label="
                    selecting
                        ? `Seleccionar imagen: ${image.prompt}`
                        : `Ver imagen: ${image.prompt}`
                "
                :aria-pressed="selecting ? selected.has(image.id) : undefined"
                data-test="gallery-item"
                @click="open(image)"
            >
                <img
                    :src="image.thumb_url"
                    :alt="image.prompt"
                    loading="lazy"
                    class="size-full object-cover transition-transform duration-300"
                    :class="
                        selected.has(image.id)
                            ? 'scale-95 rounded-md'
                            : !selecting && 'group-hover:scale-[1.03]'
                    "
                />
                <Heart
                    v-if="image.favorite"
                    class="absolute top-1.5 right-1.5 size-4 fill-rose-500 text-rose-500 drop-shadow"
                />
                <span
                    v-if="selecting"
                    class="absolute top-1.5 left-1.5 flex size-5 items-center justify-center rounded-full border-2 shadow"
                    :class="
                        selected.has(image.id)
                            ? 'border-primary bg-primary text-primary-foreground'
                            : 'border-white bg-black/30'
                    "
                    aria-hidden="true"
                >
                    <Check v-if="selected.has(image.id)" class="size-3.5" />
                </span>
            </button>

            <template #loading>
                <div class="col-span-full flex justify-center py-6">
                    <Spinner />
                </div>
            </template>
        </InfiniteScroll>

        <div
            v-else
            class="mx-auto flex max-w-sm flex-col items-center gap-3 py-16 text-center"
        >
            <ImageOff class="size-8 text-muted-foreground" />
            <template v-if="filters.q || filters.favoritas">
                <p class="text-sm text-muted-foreground">
                    No hay imágenes que coincidan.
                </p>
                <Button
                    variant="outline"
                    size="sm"
                    @click="
                        search = '';
                        apply({ q: '', favoritas: false });
                    "
                >
                    <X />
                    Quitar filtros
                </Button>
            </template>
            <template v-else>
                <p class="text-sm text-muted-foreground">
                    Todavía no generaste imágenes.
                </p>
                <Button as-child>
                    <Link :href="dashboard()">
                        <Sparkles />
                        Ir al estudio
                    </Link>
                </Button>
            </template>
        </div>
    </div>

    <ImageViewer
        v-model="viewing"
        :images="items"
        :reload="['total']"
        :can-edit="can_edit"
        @reuse="reuse"
        @vary="vary"
        @edit="edit"
        @favorited="(image, value) => favorites.set(image.id, value)"
        @deleted="(image) => removed.add(image.id)"
    />
</template>
