<template>
  <UnifiedQualityControlDialog
    :model-value="modelValue"
    source-type="production"
    :source-record="production"
    :initial-qc-id="initialQcId"
    @update:model-value="$emit('update:modelValue', $event)"
    @saved="$emit('saved', $event)"
    @deleted="$emit('deleted', $event)"
  />
</template>

<script>
import UnifiedQualityControlDialog from '@/components/quality_control/QualityControlDialog.vue';

export default {
  name: 'ProductionQualityControlDialogWrapper',
  components: { UnifiedQualityControlDialog },
  props: {
    modelValue: { type: Boolean, default: false },
    production: { type: Object, default: null },
    initialQcId: { type: [Number, String], default: null },
  },
  emits: ['update:modelValue', 'saved', 'deleted'],
};
</script>
