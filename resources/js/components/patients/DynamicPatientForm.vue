<script setup lang="ts">
import DynamicFormField from '@/components/patients/DynamicFormField.vue';
import { widthClass } from '@/lib/patientForm';
import type { PatientFormSection } from '@/types';

/**
 * A clinic's whole patient form, section by section. The answers live in the
 * caller's object, keyed by field key — the shape the API reads and writes —
 * so the same component serves the staff dialog and the public intake page.
 *
 * Fields carry a width, so short answers sit beside each other instead of
 * each taking a row. On a phone they all go full width.
 */
defineProps<{
    sections: PatientFormSection[];
    errors: Record<string, string | undefined>;
    disabled?: boolean;
}>();

const values = defineModel<Record<string, unknown>>({ required: true });
</script>

<template>
    <div class="grid gap-8">
        <section
            v-for="section in sections"
            :key="section.id"
            class="grid gap-4"
        >
            <div class="grid gap-1 border-b pb-2">
                <h3
                    class="text-xs font-medium tracking-wide text-muted-foreground uppercase"
                >
                    {{ section.name }}
                </h3>
                <p
                    v-if="section.description"
                    class="text-xs text-muted-foreground"
                >
                    {{ section.description }}
                </p>
            </div>
            <div class="grid grid-cols-12 gap-4">
                <DynamicFormField
                    v-for="field in section.fields"
                    :key="field.id"
                    :model-value="values[field.key]"
                    :field="field"
                    :error="errors[field.key]"
                    :disabled="disabled"
                    :class="widthClass(field.width)"
                    @update:model-value="(value) => (values[field.key] = value)"
                />
            </div>
        </section>
    </div>
</template>
