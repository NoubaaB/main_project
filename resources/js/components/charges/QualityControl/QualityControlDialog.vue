<template>
  <UnifiedQualityControlDialog
    :model-value="modelValue"
    source-type="charge"
    :source-record="charge"
    :initial-qc-id="initialQcId"
    @update:model-value="$emit('update:modelValue', $event)"
    @saved="$emit('saved', $event)"
    @deleted="$emit('deleted', $event)"
  />
</template>

<script>
import UnifiedQualityControlDialog from '@/components/quality_control/QualityControlDialog.vue';

export default {
  name: 'ChargeQualityControlDialogWrapper',
  components: { UnifiedQualityControlDialog },
  props: {
    modelValue: { type: Boolean, default: false },
    charge: { type: Object, default: null },
    initialQcId: { type: [Number, String], default: null },
  },
  emits: ['update:modelValue', 'saved', 'deleted'],
};
</script>
