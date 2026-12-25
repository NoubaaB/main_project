<template>
  <v-tooltip location="top">
    <template #activator="{ props: tipProps }">
      <v-btn
        v-bind="tipProps"
        type="button"
        icon
        size="34"
        rounded="lg"
        :variant="buttonVariant"
        :color="buttonColor"
        :disabled="disabled || isBusy"
        class="ai-composer-btn ai-voice-trigger-btn flex-shrink-0"
        :class="{
          'ai-voice-trigger-btn--recording': isRecording,
          'ai-voice-trigger-btn--paused': isPaused,
          'ai-voice-trigger-btn--unavailable': unavailable && !isActive,
        }"
        :aria-label="ariaLabel"
        :aria-pressed="isRecording || isPaused"
        @click="$emit('click')"
      >
        <v-progress-circular
          v-if="isBusy"
          indeterminate
          size="16"
          width="2"
          color="#42A5F5"
        />
        <v-icon v-else size="18" :color="iconColor">
          {{ buttonIcon }}
        </v-icon>
      </v-btn>
    </template>
    <span>{{ tooltipText }}</span>
  </v-tooltip>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
  status: {
    type: String,
    default: 'idle',
  },
  disabled: {
    type: Boolean,
    default: false,
  },
  unavailable: {
    type: Boolean,
    default: false,
  },
  tooltipText: {
    type: String,
    default: '',
  },
  ariaLabel: {
    type: String,
    default: '',
  },
});

defineEmits(['click']);

const isRecording = computed(() => props.status === 'recording');
const isPaused = computed(() => props.status === 'paused');
const isBusy = computed(() => props.status === 'transcribing' || props.status === 'requesting_permission');
const isActive = computed(() => isRecording.value || isPaused.value || isBusy.value);

const buttonVariant = computed(() => {
  if (isRecording.value) return 'flat';
  return 'tonal';
});

const buttonColor = computed(() => {
  if (isRecording.value) return '#EF4444';
  if (isPaused.value) return '#F59E0B';
  return '#42A5F5';
});

const iconColor = computed(() => {
  if (isRecording.value) return 'white';
  return undefined;
});

const buttonIcon = computed(() => {
  if (isRecording.value) return 'mdi-microphone';
  if (isPaused.value) return 'mdi-microphone-outline';
  if (props.unavailable) return 'mdi-microphone-off';
  return 'mdi-microphone-outline';
});
</script>
