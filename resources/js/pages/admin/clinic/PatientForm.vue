<script setup lang="ts">
import { Head, setLayoutProps } from '@inertiajs/vue3';
import {
    ArrowDown,
    ArrowUp,
    FileUp,
    GripVertical,
    Lock,
    MoreHorizontal,
    Plus,
    Printer,
    RotateCcw,
    Settings2,
    SquarePlus,
    Trash2,
} from '@lucide/vue';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import ActivityLogList from '@/components/activity/ActivityLogList.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import DynamicFormField from '@/components/patients/DynamicFormField.vue';
import FormFieldPanel from '@/components/patients/FormFieldPanel.vue';
import FormImportWizard from '@/components/patients/FormImportWizard.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { useApiQuery } from '@/composables/useApiQuery';
import { useClinic } from '@/composables/useClinic';
import { api, ApiError } from '@/lib/api';
import { downloadFile } from '@/lib/download';
import { formatDate, patientFormFieldTypeLabels } from '@/lib/format';
import { widthClass } from '@/lib/patientForm';
import { cn } from '@/lib/utils';
import { patientForm } from '@/routes/admin/clinics';
import { index as activityIndex } from '@/routes/clinic/activity';
import { pdf, reorder, show as showForm } from '@/routes/clinic/patient-form';
import {
    destroy,
    index as fieldsIndex,
    restore,
    usage,
} from '@/routes/clinic/patient-form/fields';
import {
    destroy as destroySection,
    store as storeSection,
    update as updateSection,
} from '@/routes/clinic/patient-form/sections';
import type {
    ActivityLogPage,
    PatientForm as PatientFormDefinition,
    PatientFormField,
    PatientFormFieldType,
    PatientFormFieldUsage,
    PatientFormSection,
    Wrapped,
} from '@/types';

const { clinicId, isAdmin, can } = useClinic();

setLayoutProps({
    breadcrumbs: [{ title: 'Patient form', href: patientForm(clinicId.value) }],
});

type Tab = 'form' | 'removed' | 'history';

/**
 * What the inspector on the right is editing. The canvas is the form itself,
 * so there is always exactly one thing selected or nothing at all, and the
 * panel follows it.
 */
type Selection =
    | { kind: 'field'; id: number }
    | { kind: 'section'; id: number }
    | { kind: 'new-field'; sectionId: number; type: PatientFormFieldType }
    | null;

const canAddFields = computed(() => can('clinic.patient-form.fields.store'));
const canEditFields = computed(() => can('clinic.patient-form.fields.update'));
const canRemoveFields = computed(() =>
    can('clinic.patient-form.fields.destroy'),
);
const canRestoreFields = computed(() =>
    can('clinic.patient-form.fields.restore'),
);
const canAddSections = computed(() =>
    can('clinic.patient-form.sections.store'),
);
const canEditSections = computed(() =>
    can('clinic.patient-form.sections.update'),
);
const canRemoveSections = computed(() =>
    can('clinic.patient-form.sections.destroy'),
);
const canReorder = computed(() => can('clinic.patient-form.reorder'));
const canImport = computed(() => can('clinic.patient-form.extract.store'));
// The activity log is the clinic's own record: a Clinic Admin always sees
// it, another member only with the permission for it.
const canSeeHistory = computed(
    () => isAdmin.value || can('clinic.activity.index'),
);

const tab = ref<Tab>('form');

/** Keep the open tab in the URL, so a reload and the back button land back on it. */
watch(tab, (value) => {
    const query = new URLSearchParams(window.location.search);

    if (value === 'form') {
        query.delete('tab');
    } else {
        query.set('tab', value);
    }

    const search = query.toString();
    window.history.replaceState(
        window.history.state,
        '',
        `${window.location.pathname}${search ? `?${search}` : ''}`,
    );
});

onMounted(() => {
    const requested = new URLSearchParams(window.location.search).get('tab');

    if (requested === 'removed') {
        tab.value = 'removed';
    } else if (requested === 'history' && canSeeHistory.value) {
        tab.value = 'history';
    }
});

const {
    data: definition,
    loading: definitionLoading,
    refresh: refreshDefinition,
} = useApiQuery<Wrapped<PatientFormDefinition>>(() =>
    showForm.url(clinicId.value),
);

/**
 * The live layout, held locally so a drag redraws at once and rolls back if
 * the API refuses it.
 */
const sections = ref<PatientFormSection[]>([]);

function adopt(form: PatientFormDefinition): void {
    sections.value = form.sections.map((section) => ({
        ...section,
        fields: [...section.fields],
    }));
}

watch(definition, (value) => {
    if (value) {
        adopt(value.data);
    }
});

const fieldCount = computed(() =>
    sections.value.reduce((total, section) => total + section.fields.length, 0),
);

// Selection. The canvas and the inspector are two views of the same thing.
const selection = ref<Selection>(null);

const selectedSection = computed(() => {
    if (selection.value?.kind !== 'section') {
        return null;
    }

    const id = selection.value.id;

    return sections.value.find((section) => section.id === id) ?? null;
});

const selectedField = computed(() => {
    if (selection.value?.kind !== 'field') {
        return null;
    }

    const id = selection.value.id;

    return (
        sections.value
            .flatMap((section) => section.fields)
            .find((field) => field.id === id) ?? null
    );
});

const editingField = computed(
    () =>
        selection.value?.kind === 'field' ||
        selection.value?.kind === 'new-field',
);

/** Where a question added from the palette lands. */
const targetSectionId = computed(() => {
    if (selection.value?.kind === 'new-field') {
        return selection.value.sectionId;
    }

    return (
        selectedField.value?.section_id ??
        selectedSection.value?.id ??
        sections.value[0]?.id ??
        null
    );
});

const newFieldType = computed<PatientFormFieldType | undefined>(() =>
    selection.value?.kind === 'new-field' ? selection.value.type : undefined,
);

function selectField(field: PatientFormField): void {
    selection.value = { kind: 'field', id: field.id };
}

function selectSection(section: PatientFormSection): void {
    selection.value = { kind: 'section', id: section.id };
}

function addQuestion(
    sectionId: number | null,
    type: PatientFormFieldType = 'TEXT',
): void {
    const section = sectionId ?? sections.value[0]?.id;

    if (section === undefined) {
        return;
    }

    selection.value = { kind: 'new-field', sectionId: section, type };
}

/** The palette, so a question can be started as the type it wants to be. */
const paletteTypes = Object.entries(patientFormFieldTypeLabels) as Array<
    [PatientFormFieldType, string]
>;

// Dragging. A field can move within or between sections; a section moves as
// a whole, carrying its questions. What is being dragged travels in the
// drag's own payload, so a drop never has to trust component state.
const sectionPrefix = 'section:';
const draggingFieldId = ref<number | null>(null);
const draggingSectionId = ref<number | null>(null);
const reordering = ref(false);

/**
 * Send the whole layout: the order of the sections, and the order of the
 * fields inside each. The API writes one activity entry for the move.
 */
async function persistLayout(next: PatientFormSection[]): Promise<void> {
    const previous = sections.value;

    sections.value = next;
    reordering.value = true;

    try {
        const response = await api.put<Wrapped<PatientFormDefinition>>(
            reorder.url(clinicId.value),
            {
                sections: next.map((section, position) => ({
                    id: section.id,
                    position,
                })),
                order: next.flatMap((section) =>
                    section.fields.map((field, position) => ({
                        id: field.id,
                        position,
                        section_id: section.id,
                    })),
                ),
            },
        );
        adopt(response.data);
    } catch (error) {
        sections.value = previous;
        toast.error(
            error instanceof ApiError
                ? error.firstMessage
                : 'Could not save the new layout.',
        );
    } finally {
        reordering.value = false;
    }
}

/** A copy of the layout that is safe to splice. */
function draft(): PatientFormSection[] {
    return sections.value.map((section) => ({
        ...section,
        fields: [...section.fields],
    }));
}

function locate(
    layout: PatientFormSection[],
    fieldId: number,
): { section: number; index: number } | null {
    for (const [section, group] of layout.entries()) {
        const index = group.fields.findIndex((field) => field.id === fieldId);

        if (index !== -1) {
            return { section, index };
        }
    }

    return null;
}

/** Firefox only starts a drag once the event carries some data. */
function startFieldDrag(event: DragEvent, field: PatientFormField): void {
    if (!canReorder.value || !event.dataTransfer) {
        event.preventDefault();

        return;
    }

    draggingFieldId.value = field.id;
    draggingSectionId.value = null;
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', String(field.id));
}

function startSectionDrag(event: DragEvent, section: PatientFormSection): void {
    if (!canReorder.value || !event.dataTransfer) {
        event.preventDefault();

        return;
    }

    draggingSectionId.value = section.id;
    draggingFieldId.value = null;
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', `${sectionPrefix}${section.id}`);
}

/**
 * What a drop is carrying. Normally the drag that is still in flight; the
 * drag's own payload is the fallback, because `dragend` clears the refs and
 * is not guaranteed to arrive after `drop`.
 */
function dragged(
    event: DragEvent,
): { field: number } | { section: number } | null {
    if (draggingSectionId.value !== null) {
        return { section: draggingSectionId.value };
    }

    if (draggingFieldId.value !== null) {
        return { field: draggingFieldId.value };
    }

    const payload = event.dataTransfer?.getData('text/plain') ?? '';

    if (payload.startsWith(sectionPrefix)) {
        const id = Number(payload.slice(sectionPrefix.length));

        return Number.isInteger(id) ? { section: id } : null;
    }

    const id = Number(payload);

    return payload !== '' && Number.isInteger(id) ? { field: id } : null;
}

function dropOnField(event: DragEvent, target: PatientFormField): void {
    const source = dragged(event);
    draggingFieldId.value = null;
    draggingSectionId.value = null;

    if (!canReorder.value || source === null || !('field' in source)) {
        return;
    }

    const sourceId = source.field;

    if (sourceId === target.id) {
        return;
    }

    const layout = draft();
    const from = locate(layout, sourceId);
    const to = locate(layout, target.id);

    if (!from || !to) {
        return;
    }

    // Dropping onto a question takes its place, and its section with it.
    const [moved] = layout[from.section].fields.splice(from.index, 1);
    layout[to.section].fields.splice(to.index, 0, moved);

    void persistLayout(layout);
}

/** Dropping on a heading, or on the space under one, appends to it. */
function dropOnSection(event: DragEvent, target: PatientFormSection): void {
    const source = dragged(event);
    draggingSectionId.value = null;
    draggingFieldId.value = null;

    if (!canReorder.value || source === null) {
        return;
    }

    if ('section' in source) {
        moveSectionTo(source.section, target.id);

        return;
    }

    const layout = draft();
    const from = locate(layout, source.field);
    const to = layout.findIndex((section) => section.id === target.id);

    if (!from || to === -1 || from.section === to) {
        return;
    }

    const [moved] = layout[from.section].fields.splice(from.index, 1);
    layout[to].fields.push(moved);

    void persistLayout(layout);
}

function moveSectionTo(sourceId: number, targetId: number): void {
    if (sourceId === targetId) {
        return;
    }

    const layout = draft();
    const from = layout.findIndex((section) => section.id === sourceId);
    const to = layout.findIndex((section) => section.id === targetId);

    if (from === -1 || to === -1) {
        return;
    }

    const [moved] = layout.splice(from, 1);
    layout.splice(to, 0, moved);

    void persistLayout(layout);
}

/** The same moves without a mouse, from the row's menu. */
function nudgeField(field: PatientFormField, delta: number): void {
    const layout = draft();
    const at = locate(layout, field.id);

    if (!at) {
        return;
    }

    const [moved] = layout[at.section].fields.splice(at.index, 1);
    const to = at.index + delta;

    if (to < 0) {
        // Off the top of a section is into the bottom of the one above.
        const above = at.section - 1;

        if (above < 0) {
            return;
        }

        layout[above].fields.push(moved);
    } else if (to > layout[at.section].fields.length) {
        const below = at.section + 1;

        if (below >= layout.length) {
            return;
        }

        layout[below].fields.unshift(moved);
    } else {
        layout[at.section].fields.splice(to, 0, moved);
    }

    void persistLayout(layout);
}

function nudgeSection(section: PatientFormSection, delta: number): void {
    const layout = draft();
    const from = layout.findIndex((item) => item.id === section.id);
    const to = from + delta;

    if (from === -1 || to < 0 || to >= layout.length) {
        return;
    }

    const [moved] = layout.splice(from, 1);
    layout.splice(to, 0, moved);

    void persistLayout(layout);
}

// Sections. A heading is created straight away and named in the inspector,
// so the form takes shape before any question is written.
const addingSection = ref(false);
const sectionNameInput = ref<HTMLInputElement | null>(null);

/** "New section", then "New section 2" — a name the form does not have yet. */
function unusedSectionName(): string {
    const taken = new Set(sections.value.map((section) => section.name));

    if (!taken.has('New section')) {
        return 'New section';
    }

    let suffix = 2;

    while (taken.has(`New section ${suffix}`)) {
        suffix += 1;
    }

    return `New section ${suffix}`;
}

async function addSection(): Promise<void> {
    addingSection.value = true;

    try {
        const response = await api.post<Wrapped<PatientFormSection>>(
            storeSection.url(clinicId.value),
            { name: unusedSectionName() },
        );

        await refreshDefinition();
        selection.value = { kind: 'section', id: response.data.id };
        await nextTick();
        sectionNameInput.value?.select();
    } catch (error) {
        toast.error(
            error instanceof ApiError
                ? error.firstMessage
                : 'Could not add the section.',
        );
    } finally {
        addingSection.value = false;
    }
}

const sectionDraft = ref({ name: '', description: '' });
const sectionError = ref<string | null>(null);
const savingSection = ref(false);

watch(selectedSection, (section) => {
    sectionError.value = null;
    sectionDraft.value = {
        name: section?.name ?? '',
        description: section?.description ?? '',
    };
});

async function saveSection(): Promise<void> {
    const section = selectedSection.value;

    if (!section) {
        return;
    }

    savingSection.value = true;
    sectionError.value = null;

    try {
        await api.put(
            updateSection.url({
                clinic: clinicId.value,
                patientFormSection: section.id,
            }),
            {
                name: sectionDraft.value.name,
                description: sectionDraft.value.description || null,
            },
        );
        toast.success('Section saved.');
        await refreshDefinition();
    } catch (error) {
        sectionError.value =
            error instanceof ApiError
                ? error.firstMessage
                : 'Could not save the section.';
    } finally {
        savingSection.value = false;
    }
}

// Removing a section never removes a question: they move to the heading
// above. The prompt says so, because that is the part worth knowing.
const removingSection = ref<PatientFormSection | null>(null);
const removeSectionOpen = ref(false);
const removeSectionProcessing = ref(false);

function confirmRemoveSection(section: PatientFormSection): void {
    removingSection.value = section;
    removeSectionOpen.value = true;
}

const removeSectionDescription = computed(() => {
    const section = removingSection.value;

    if (!section) {
        return '';
    }

    if (section.fields.length === 0) {
        return 'This section is empty, so nothing moves.';
    }

    const index = sections.value.findIndex((item) => item.id === section.id);
    const destination = sections.value[index === 0 ? 1 : index - 1];
    const count = section.fields.length;

    return `Its ${count} ${count === 1 ? 'question moves' : 'questions move'} to “${destination?.name}”. Nothing is deleted and no answers are lost.`;
});

async function removeSection(): Promise<void> {
    const section = removingSection.value;

    if (!section) {
        return;
    }

    removeSectionProcessing.value = true;

    try {
        await api.delete(
            destroySection.url({
                clinic: clinicId.value,
                patientFormSection: section.id,
            }),
        );
        toast.success(`${section.name} removed. Its questions were kept.`);
        removeSectionOpen.value = false;
        selection.value = null;
        await refreshDefinition();
    } catch (error) {
        toast.error(
            error instanceof ApiError
                ? error.firstMessage
                : 'Could not remove the section.',
        );
    } finally {
        removeSectionProcessing.value = false;
    }
}

const { data: archived, refresh: refreshArchived } = useApiQuery<{
    data: PatientFormField[];
}>(() =>
    tab.value === 'removed'
        ? fieldsIndex.url(clinicId.value, {
              query: { state: 'archived', with_usage: 1 },
          })
        : null,
);

const { data: history, loading: historyLoading } = useApiQuery<ActivityLogPage>(
    () =>
        tab.value === 'history' && canSeeHistory.value
            ? activityIndex.url(clinicId.value, {
                  query: { category: 'patients', per_page: 30 },
              })
            : null,
);

const importOpen = ref(false);

// Removal. Answers survive a removal, so the prompt names how many there are.
const removing = ref<PatientFormField | null>(null);
const removeOpen = ref(false);
const removeProcessing = ref(false);
const answerCount = ref<number | null>(null);

async function confirmRemove(field: PatientFormField): Promise<void> {
    removing.value = field;
    answerCount.value = null;
    removeOpen.value = true;

    try {
        const response = await api.get<Wrapped<PatientFormFieldUsage>>(
            usage.url({ clinic: clinicId.value, patientFormField: field.id }),
        );

        if (removing.value?.id === field.id) {
            answerCount.value = response.data.answer_count;
        }
    } catch {
        // The count is only there to word the warning; the API still refuses
        // an unconfirmed removal, so a failed count changes nothing.
    }
}

const removeDescription = computed(() => {
    const label = removing.value?.label ?? 'This field';

    if (answerCount.value === null) {
        return `Checking how many patients have answered “${label}”…`;
    }

    if (answerCount.value === 0) {
        return `Nobody has answered “${label}” yet. It moves to the Removed tab, where you can put it back.`;
    }

    return `${answerCount.value} ${answerCount.value === 1 ? 'patient has' : 'patients have'} answered this. Their answers are kept and come back if you restore it.`;
});

async function remove(): Promise<void> {
    const field = removing.value;

    if (!field) {
        return;
    }

    removeProcessing.value = true;

    const url = (confirm: boolean) =>
        destroy.url(
            { clinic: clinicId.value, patientFormField: field.id },
            confirm ? { query: { confirm: 1 } } : undefined,
        );

    try {
        try {
            await api.delete(url(false));
        } catch (error) {
            // The API refuses to hide a question patients have answered until
            // it is told the answers are understood. They just were.
            if (
                error instanceof ApiError &&
                error.status === 422 &&
                'patient_form_field' in error.errors
            ) {
                await api.delete(url(true));
            } else {
                throw error;
            }
        }

        toast.success(`${field.label} removed. Its answers are kept.`);
        removeOpen.value = false;
        selection.value = null;
        await refreshDefinition();
    } catch (error) {
        toast.error(
            error instanceof ApiError
                ? error.firstMessage
                : 'Could not remove the field.',
        );
    } finally {
        removeProcessing.value = false;
    }
}

const restoring = ref<number[]>([]);

async function restoreField(field: PatientFormField): Promise<void> {
    restoring.value = [...restoring.value, field.id];

    try {
        await api.post(
            restore.url({ clinic: clinicId.value, patientFormField: field.id }),
        );
        toast.success(`${field.label} is back on the form, with its answers.`);
        await Promise.all([refreshDefinition(), refreshArchived()]);
    } catch (error) {
        toast.error(
            error instanceof ApiError
                ? error.firstMessage
                : 'Could not restore the field.',
        );
    } finally {
        restoring.value = restoring.value.filter((id) => id !== field.id);
    }
}

// The blank, printable form, built from this same definition.
const printing = ref(false);

async function printBlank(): Promise<void> {
    printing.value = true;

    try {
        await downloadFile(pdf.url(clinicId.value), 'patient-form.pdf');
    } catch (error) {
        toast.error(
            error instanceof ApiError
                ? error.message
                : 'Could not download the form.',
        );
    } finally {
        printing.value = false;
    }
}
</script>

<template>
    <Head title="Patient form" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Patient form"
            description="Everything a patient record holds. Build it in sections: the canvas below is exactly what staff and patients see."
        >
            <template #actions>
                <Button
                    v-if="canImport"
                    variant="outline"
                    @click="importOpen = true"
                >
                    <FileUp />
                    Import
                </Button>
                <Button
                    variant="outline"
                    :disabled="printing"
                    @click="printBlank"
                >
                    <Spinner v-if="printing" />
                    <Printer v-else />
                    Print blank
                </Button>
                <Button
                    v-if="canAddSections"
                    :disabled="addingSection"
                    @click="addSection"
                >
                    <Spinner v-if="addingSection" />
                    <SquarePlus v-else />
                    Add section
                </Button>
            </template>
        </PageHeader>

        <Tabs v-model="tab">
            <TabsList>
                <TabsTrigger value="form">Form</TabsTrigger>
                <TabsTrigger value="removed">Removed</TabsTrigger>
                <TabsTrigger v-if="canSeeHistory" value="history">
                    History
                </TabsTrigger>
            </TabsList>

            <TabsContent value="form" class="mt-6">
                <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_22rem]">
                    <!-- The canvas: the form as it is actually rendered. -->
                    <div class="space-y-4">
                        <div
                            v-if="definitionLoading && !definition"
                            class="space-y-4"
                        >
                            <Skeleton
                                v-for="row in 3"
                                :key="row"
                                class="h-44"
                            />
                        </div>

                        <template v-else>
                            <Card
                                v-for="(section, index) in sections"
                                :key="section.id"
                                :class="
                                    cn(
                                        'animate__animated animate__fadeInUp gap-0 overflow-hidden py-0 transition-colors',
                                        selectedSection?.id === section.id &&
                                            'border-teal-600 ring-2 ring-teal-600',
                                        draggingSectionId === section.id &&
                                            'opacity-50',
                                    )
                                "
                                style="--animate-duration: 0.4s"
                                @dragover.prevent
                                @drop.prevent="dropOnSection($event, section)"
                            >
                                <div
                                    class="flex items-center gap-2 border-b bg-muted/60 px-3 py-2"
                                >
                                    <!-- The grip is the handle, not the whole
                                         header: the header is mostly buttons,
                                         and a button swallows the drag. -->
                                    <span
                                        v-if="canReorder"
                                        draggable="true"
                                        role="button"
                                        tabindex="-1"
                                        :aria-label="`Drag to reorder ${section.name}`"
                                        class="shrink-0 cursor-grab p-0.5 text-muted-foreground"
                                        @dragstart="
                                            startSectionDrag($event, section)
                                        "
                                        @dragend="draggingSectionId = null"
                                    >
                                        <GripVertical
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                    </span>
                                    <button
                                        type="button"
                                        class="min-w-0 flex-1 text-left"
                                        :aria-pressed="
                                            selectedSection?.id === section.id
                                        "
                                        @click="selectSection(section)"
                                    >
                                        <span
                                            class="block truncate text-sm font-semibold"
                                        >
                                            {{ section.name }}
                                        </span>
                                        <span
                                            class="block truncate text-xs text-muted-foreground"
                                        >
                                            {{
                                                section.description ||
                                                `${section.fields.length} ${section.fields.length === 1 ? 'question' : 'questions'}`
                                            }}
                                        </span>
                                    </button>

                                    <Button
                                        v-if="canAddFields"
                                        size="sm"
                                        variant="ghost"
                                        class="shrink-0"
                                        @click="addQuestion(section.id)"
                                    >
                                        <Plus />
                                        Question
                                    </Button>

                                    <DropdownMenu
                                        v-if="
                                            canEditSections ||
                                            canReorder ||
                                            canRemoveSections
                                        "
                                    >
                                        <DropdownMenuTrigger as-child>
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                class="size-8 shrink-0"
                                                :aria-label="`Actions for ${section.name}`"
                                            >
                                                <MoreHorizontal />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end">
                                            <DropdownMenuItem
                                                v-if="canEditSections"
                                                @select="selectSection(section)"
                                            >
                                                <Settings2 />
                                                Rename
                                            </DropdownMenuItem>
                                            <DropdownMenuItem
                                                v-if="canReorder"
                                                :disabled="index === 0"
                                                @select="
                                                    nudgeSection(section, -1)
                                                "
                                            >
                                                <ArrowUp />
                                                Move up
                                            </DropdownMenuItem>
                                            <DropdownMenuItem
                                                v-if="canReorder"
                                                :disabled="
                                                    index ===
                                                    sections.length - 1
                                                "
                                                @select="
                                                    nudgeSection(section, 1)
                                                "
                                            >
                                                <ArrowDown />
                                                Move down
                                            </DropdownMenuItem>
                                            <template v-if="canRemoveSections">
                                                <DropdownMenuSeparator />
                                                <DropdownMenuItem
                                                    variant="destructive"
                                                    :disabled="
                                                        sections.length < 2
                                                    "
                                                    @select="
                                                        confirmRemoveSection(
                                                            section,
                                                        )
                                                    "
                                                >
                                                    <Trash2 />
                                                    Remove section
                                                </DropdownMenuItem>
                                            </template>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </div>

                                <div class="p-3">
                                    <div
                                        v-if="section.fields.length"
                                        class="grid grid-cols-12 gap-3"
                                    >
                                        <div
                                            v-for="field in section.fields"
                                            :key="field.id"
                                            :class="widthClass(field.width)"
                                            :draggable="canReorder"
                                            @dragstart.stop="
                                                startFieldDrag($event, field)
                                            "
                                            @dragend.stop="
                                                draggingFieldId = null
                                            "
                                            @dragover.prevent
                                            @drop.prevent.stop="
                                                dropOnField($event, field)
                                            "
                                        >
                                            <div
                                                role="button"
                                                tabindex="0"
                                                :aria-pressed="
                                                    selectedField?.id ===
                                                    field.id
                                                "
                                                :aria-label="`Edit ${field.label}`"
                                                :class="
                                                    cn(
                                                        'group relative h-full rounded-lg border bg-card p-3 text-left transition-colors',
                                                        selectedField?.id ===
                                                            field.id
                                                            ? 'border-teal-600 ring-2 ring-teal-600'
                                                            : 'hover:bg-accent/40',
                                                        draggingFieldId ===
                                                            field.id &&
                                                            'opacity-50',
                                                    )
                                                "
                                                @click="selectField(field)"
                                                @keydown.enter.prevent="
                                                    selectField(field)
                                                "
                                                @keydown.space.prevent="
                                                    selectField(field)
                                                "
                                            >
                                                <!-- The real control, so the canvas is the preview. -->
                                                <div
                                                    class="pointer-events-none"
                                                >
                                                    <DynamicFormField
                                                        :field="field"
                                                        disabled
                                                    />
                                                </div>

                                                <div
                                                    class="mt-2 flex flex-wrap items-center gap-1.5"
                                                >
                                                    <Badge
                                                        variant="outline"
                                                        class="font-mono text-[10px] font-normal"
                                                    >
                                                        {{ field.key }}
                                                    </Badge>
                                                    <Badge
                                                        v-if="field.is_built_in"
                                                        variant="secondary"
                                                        class="gap-1 text-[10px] font-normal"
                                                    >
                                                        <Lock class="size-3" />
                                                        Built-in
                                                    </Badge>
                                                    <Badge
                                                        v-if="field.is_required"
                                                        variant="outline"
                                                        class="text-[10px] font-normal"
                                                    >
                                                        Required
                                                    </Badge>
                                                </div>

                                                <DropdownMenu
                                                    v-if="
                                                        canReorder ||
                                                        (canRemoveFields &&
                                                            !field.is_built_in)
                                                    "
                                                >
                                                    <DropdownMenuTrigger
                                                        as-child
                                                    >
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            class="absolute top-1 right-1 size-7 opacity-0 transition-opacity group-hover:opacity-100 focus-visible:opacity-100"
                                                            :aria-label="`Actions for ${field.label}`"
                                                            @click.stop
                                                        >
                                                            <MoreHorizontal />
                                                        </Button>
                                                    </DropdownMenuTrigger>
                                                    <DropdownMenuContent
                                                        align="end"
                                                    >
                                                        <DropdownMenuItem
                                                            v-if="canReorder"
                                                            @select="
                                                                nudgeField(
                                                                    field,
                                                                    -1,
                                                                )
                                                            "
                                                        >
                                                            <ArrowUp />
                                                            Move up
                                                        </DropdownMenuItem>
                                                        <DropdownMenuItem
                                                            v-if="canReorder"
                                                            @select="
                                                                nudgeField(
                                                                    field,
                                                                    1,
                                                                )
                                                            "
                                                        >
                                                            <ArrowDown />
                                                            Move down
                                                        </DropdownMenuItem>
                                                        <DropdownMenuItem
                                                            v-if="
                                                                canRemoveFields &&
                                                                !field.is_built_in
                                                            "
                                                            variant="destructive"
                                                            @select="
                                                                confirmRemove(
                                                                    field,
                                                                )
                                                            "
                                                        >
                                                            <Trash2 />
                                                            Remove
                                                        </DropdownMenuItem>
                                                    </DropdownMenuContent>
                                                </DropdownMenu>
                                            </div>
                                        </div>
                                    </div>

                                    <button
                                        v-else
                                        type="button"
                                        class="w-full rounded-lg border border-dashed px-4 py-8 text-center text-sm text-muted-foreground transition-colors hover:bg-accent/40"
                                        @click="addQuestion(section.id)"
                                    >
                                        Nothing here yet. Add the first question
                                        for “{{ section.name }}”.
                                    </button>
                                </div>
                            </Card>

                            <button
                                v-if="canAddSections"
                                type="button"
                                class="flex w-full items-center justify-center gap-2 rounded-xl border border-dashed py-4 text-sm font-medium text-muted-foreground transition-colors hover:bg-accent/40"
                                :disabled="addingSection"
                                @click="addSection"
                            >
                                <Spinner v-if="addingSection" />
                                <SquarePlus v-else class="size-4" />
                                Add another section
                            </button>
                        </template>
                    </div>

                    <!-- The inspector: whatever is selected, or the palette. -->
                    <Card class="h-fit gap-0 py-0 xl:sticky xl:top-6">
                        <div
                            class="flex items-center justify-between gap-2 border-b px-4 py-3"
                        >
                            <h2 class="text-sm font-semibold">
                                {{
                                    editingField
                                        ? selectedField
                                            ? 'Question'
                                            : 'New question'
                                        : selectedSection
                                          ? 'Section'
                                          : 'Add a question'
                                }}
                            </h2>
                            <Spinner v-if="reordering" class="shrink-0" />
                        </div>

                        <div class="p-4">
                            <FormFieldPanel
                                v-if="editingField"
                                :key="
                                    selectedField
                                        ? `field-${selectedField.id}`
                                        : `new-${targetSectionId}-${newFieldType}`
                                "
                                :field="selectedField"
                                :sections="sections"
                                :default-section-id="targetSectionId"
                                :default-type="newFieldType"
                                :can-edit="
                                    selectedField ? canEditFields : canAddFields
                                "
                                @saved="
                                    (field) => {
                                        toast.success(`${field.label} saved.`);
                                        selection = {
                                            kind: 'field',
                                            id: field.id,
                                        };
                                        refreshDefinition();
                                    }
                                "
                                @cancel="selection = null"
                                @remove="confirmRemove"
                            />

                            <div v-else-if="selectedSection" class="grid gap-4">
                                <FormField
                                    label="Name"
                                    for="section-name"
                                    :error="sectionError ?? undefined"
                                    hint="The heading patients see above these questions."
                                >
                                    <Input
                                        id="section-name"
                                        ref="sectionNameInput"
                                        v-model="sectionDraft.name"
                                        :disabled="!canEditSections"
                                    />
                                </FormField>

                                <FormField
                                    label="Description"
                                    for="section-description"
                                    hint="Optional. A line of guidance printed under the heading."
                                >
                                    <Textarea
                                        id="section-description"
                                        v-model="sectionDraft.description"
                                        rows="3"
                                        :disabled="!canEditSections"
                                    />
                                </FormField>

                                <div class="flex flex-wrap gap-2">
                                    <Button
                                        v-if="canEditSections"
                                        :disabled="savingSection"
                                        @click="saveSection"
                                    >
                                        <Spinner v-if="savingSection" />
                                        Save section
                                    </Button>
                                    <Button
                                        variant="outline"
                                        @click="selection = null"
                                    >
                                        Done
                                    </Button>
                                    <Button
                                        v-if="
                                            canRemoveSections &&
                                            sections.length > 1
                                        "
                                        variant="ghost"
                                        class="text-destructive hover:text-destructive"
                                        @click="
                                            confirmRemoveSection(
                                                selectedSection,
                                            )
                                        "
                                    >
                                        <Trash2 />
                                        Remove
                                    </Button>
                                </div>
                            </div>

                            <div v-else class="grid gap-3">
                                <p class="text-xs text-muted-foreground">
                                    Pick a question type to add to
                                    <span class="font-medium">{{
                                        sections.find(
                                            (section) =>
                                                section.id === targetSectionId,
                                        )?.name ?? 'the form'
                                    }}</span
                                    >, or click anything on the canvas to edit
                                    it.
                                </p>

                                <div class="grid grid-cols-2 gap-2">
                                    <Button
                                        v-for="[type, label] in paletteTypes"
                                        :key="type"
                                        variant="outline"
                                        size="sm"
                                        class="justify-start font-normal"
                                        :disabled="
                                            !canAddFields ||
                                            targetSectionId === null
                                        "
                                        @click="
                                            addQuestion(targetSectionId, type)
                                        "
                                    >
                                        <Plus />
                                        {{ label }}
                                    </Button>
                                </div>

                                <p
                                    class="border-t pt-3 text-xs text-muted-foreground"
                                >
                                    {{ fieldCount }}
                                    {{
                                        fieldCount === 1
                                            ? 'question'
                                            : 'questions'
                                    }}
                                    across {{ sections.length }}
                                    {{
                                        sections.length === 1
                                            ? 'section'
                                            : 'sections'
                                    }}.
                                    {{
                                        canReorder
                                            ? 'Drag a question to move it, or drag a section to reorder the form.'
                                            : ''
                                    }}
                                </p>
                            </div>
                        </div>
                    </Card>
                </div>
            </TabsContent>

            <TabsContent value="removed" class="mt-6">
                <Card
                    class="animate__animated animate__fadeInUp overflow-hidden py-0"
                    style="--animate-duration: 0.5s"
                >
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Field</TableHead>
                                <TableHead>Key</TableHead>
                                <TableHead class="hidden md:table-cell"
                                    >Type</TableHead
                                >
                                <TableHead>Answers</TableHead>
                                <TableHead class="hidden md:table-cell"
                                    >Removed</TableHead
                                >
                                <TableHead class="w-28" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            <template v-if="!archived">
                                <TableRow v-for="row in 3" :key="row">
                                    <TableCell colspan="6">
                                        <Skeleton class="h-6 w-full" />
                                    </TableCell>
                                </TableRow>
                            </template>
                            <TableRow
                                v-for="field in archived?.data ?? []"
                                :key="field.id"
                            >
                                <TableCell class="font-medium">{{
                                    field.label
                                }}</TableCell>
                                <TableCell
                                    class="font-mono text-xs text-muted-foreground"
                                    >{{ field.key }}</TableCell
                                >
                                <TableCell
                                    class="hidden text-muted-foreground md:table-cell"
                                    >{{
                                        patientFormFieldTypeLabels[field.type]
                                    }}</TableCell
                                >
                                <TableCell class="text-muted-foreground">
                                    {{ field.answer_count ?? 0 }}
                                    {{
                                        (field.answer_count ?? 0) === 1
                                            ? 'answer'
                                            : 'answers'
                                    }}
                                    kept
                                </TableCell>
                                <TableCell
                                    class="hidden text-muted-foreground md:table-cell"
                                    >{{
                                        formatDate(field.archived_at)
                                    }}</TableCell
                                >
                                <TableCell class="text-right">
                                    <Button
                                        v-if="canRestoreFields"
                                        size="sm"
                                        variant="outline"
                                        :disabled="restoring.includes(field.id)"
                                        @click="restoreField(field)"
                                    >
                                        <Spinner
                                            v-if="restoring.includes(field.id)"
                                        />
                                        <RotateCcw v-else />
                                        Restore
                                    </Button>
                                </TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                    <EmptyState
                        v-if="archived && archived.data.length === 0"
                        title="Nothing has been removed from this form."
                        description="Removing a question only hides it. The answers patients already gave stay in the record and come back if you restore it."
                    />
                </Card>
            </TabsContent>

            <TabsContent v-if="canSeeHistory" value="history" class="mt-6">
                <div class="flex flex-col gap-4">
                    <p class="text-sm text-muted-foreground">
                        Who changed the form and what changed — sections and
                        fields added, renamed, retyped, moved, removed and
                        restored. Entries cannot be edited or deleted.
                    </p>
                    <Card
                        class="animate__animated animate__fadeInUp gap-0 overflow-hidden py-0"
                        style="--animate-duration: 0.5s"
                    >
                        <ActivityLogList
                            :logs="history?.data ?? null"
                            :loading="historyLoading"
                            hide-support-names
                        />
                        <EmptyState
                            v-if="history && history.data.length === 0"
                            title="No changes yet"
                            description="Every edit to the patient form is recorded here, along with who made it."
                        />
                    </Card>
                </div>
            </TabsContent>
        </Tabs>
    </div>

    <FormImportWizard
        v-if="canImport"
        v-model:open="importOpen"
        @saved="
            (added) => {
                toast.success(
                    `${added.length} ${added.length === 1 ? 'field' : 'fields'} added to the form.`,
                );
                refreshDefinition();
            }
        "
    />
    <ConfirmDialog
        v-model:open="removeOpen"
        :title="`Remove “${removing?.label}” from the form?`"
        :description="removeDescription"
        confirm-label="Remove"
        :processing="removeProcessing"
        @confirm="remove"
    />
    <ConfirmDialog
        v-model:open="removeSectionOpen"
        :title="`Remove the “${removingSection?.name}” section?`"
        :description="removeSectionDescription"
        confirm-label="Remove section"
        :processing="removeSectionProcessing"
        @confirm="removeSection"
    />
</template>
