<template>
  <v-dialog
    :model-value="modelValue"
    max-width="560"
    :retain-focus="false"
    @update:model-value="$emit('update:modelValue', $event)"
  >
    <v-card class="rounded-xl overflow-hidden mrl-dialog-card">
      <!-- Gradient Brand Header -->
      <div class="mrl-dialog-header">
        <v-icon size="20" class="mr-2">mdi-link-variant-plus</v-icon>
        <span>{{ $t('manual_reset_link_modal_title') }}</span>
        <v-spacer></v-spacer>
        <v-btn icon variant="text" color="white" size="small" @click="$emit('update:modelValue', false)">
          <v-icon>mdi-close</v-icon>
        </v-btn>
      </div>

      <v-card-text ref="dialogBody" class="pa-5">
        <p v-if="user" class="text-body-2 text-medium-emphasis mb-4">
          {{ $t('manual_reset_link_modal_desc', { name: user.name || '', email: user.email || '' }) }}
        </p>

        <!-- Copied Status Banner -->
        <v-alert
          v-if="autoCopied || copied"
          type="success"
          variant="tonal"
          rounded="lg"
          density="compact"
          icon="mdi-check-circle-outline"
          class="mb-4"
        >
          <span class="text-caption font-weight-bold">{{ $t('reset_link_copied') }}</span>
        </v-alert>

        <!-- Expiry Pill -->
        <div class="mb-3">
          <v-chip size="small" color="#1565C0" variant="tonal" class="font-weight-bold" prepend-icon="mdi-timer-sand">
            {{ $t('reset_link_expires_in', { minutes: expireMinutes || 60 }) }}
          </v-chip>
        </div>

        <!-- Copyable Link Input (AddCharge style: outlined, compact, rounded-lg) -->
        <v-text-field
          :model-value="resetUrl"
          :label="$t('recovery_link_label')"
          variant="outlined"
          density="compact"
          rounded="lg"
          color="#1565C0"
          prepend-inner-icon="mdi-link-variant"
          readonly
          hide-details
          @focus="$event.target.select()"
        >
          <template #append-inner>
            <v-tooltip :text="copied ? $t('reset_link_copied') : $t('copy_reset_link')" location="top">
              <template #activator="{ props: tipProps }">
                <v-btn
                  v-bind="tipProps"
                  icon
                  size="x-small"
                  variant="text"
                  :color="copied ? 'success' : '#1565C0'"
                  @click="handleCopy"
                >
                  <v-icon size="16">{{ copied ? 'mdi-check' : 'mdi-content-copy' }}</v-icon>
                </v-btn>
              </template>
            </v-tooltip>
          </template>
        </v-text-field>
      </v-card-text>

      <v-divider></v-divider>

      <v-card-actions class="pa-4 d-flex align-center flex-wrap ga-2">
        <v-btn
          color="#1565C0"
          variant="flat"
          rounded="lg"
          class="text-none font-weight-bold text-white"
          :prepend-icon="copied ? 'mdi-check' : 'mdi-content-copy'"
          @click="handleCopy"
        >
          {{ copied ? $t('reset_link_copied') : $t('copy_reset_link') }}
        </v-btn>

        <v-btn
          v-if="whatsappHref"
          :href="whatsappHref"
          target="_blank"
          rel="noopener noreferrer"
          color="#25D366"
          variant="tonal"
          rounded="lg"
          class="text-none font-weight-bold"
          prepend-icon="mdi-whatsapp"
        >
          {{ $t('share_link_via_whatsapp') }}
        </v-btn>

        <v-spacer></v-spacer>

        <v-btn variant="text" rounded="lg" class="text-none" @click="$emit('update:modelValue', false)">
          {{ $t('close') }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script>
import { copyTextReliable } from '@/utils/recoveryLinkHelper';

export default {
  name: 'ManualResetLinkDialog',
  props: {
    modelValue: {
      type: Boolean,
      default: false,
    },
    user: {
      type: Object,
      default: null,
    },
    resetUrl: {
      type: String,
      default: '',
    },
    whatsappText: {
      type: String,
      default: '',
    },
    expireMinutes: {
      type: Number,
      default: 60,
    },
    autoCopied: {
      type: Boolean,
      default: false,
    },
  },
  emits: ['update:modelValue', 'copied'],
  data() {
    return {
      copied: false,
      copyResetTimer: null,
    };
  },
  computed: {
    whatsappHref() {
      const msg = String(this.whatsappText || this.resetUrl || '').trim();
      if (!msg) return '';
      return `https://wa.me/?text=${encodeURIComponent(msg)}`;
    },
  },
  watch: {
    modelValue(open) {
      if (open) {
        this.copied = Boolean(this.autoCopied);
      } else if (this.copyResetTimer) {
        clearTimeout(this.copyResetTimer);
        this.copyResetTimer = null;
      }
    },
  },
  beforeUnmount() {
    if (this.copyResetTimer) {
      clearTimeout(this.copyResetTimer);
    }
  },
  methods: {
    async handleCopy() {
      const container = this.$refs.dialogBody?.$el || this.$refs.dialogBody || null;
      const ok = await copyTextReliable(this.resetUrl, container);
      if (ok) {
        this.copied = true;
        this.$emit('copied', this.resetUrl);
        if (this.copyResetTimer) clearTimeout(this.copyResetTimer);
        this.copyResetTimer = setTimeout(() => {
          this.copied = false;
        }, 2500);
      }
    },
  },
};
</script>

<style scoped>
.mrl-dialog-header {
  background: linear-gradient(135deg, #880E4F 0%, #AD1457 50%, #1565C0 100%);
  color: #FFFFFF;
  padding: 15px 20px;
  display: flex;
  align-items: center;
  font-size: 15.5px;
  font-weight: 700;
}
</style>
