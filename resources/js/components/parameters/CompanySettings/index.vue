<template>
  <v-card class="cs-card" elevation="0">
    <div class="cs-hero"><div class="cs-hero-inner"><div class="d-flex align-center ga-4"><div class="cs-hero-icon"><v-icon size="28" color="white">mdi-domain</v-icon></div><div><div class="cs-hero-title">{{ $t('company_settings') }}</div><div class="text-white text-caption" style="opacity:.7">{{ $t('company_settings_desc') }}</div></div></div></div></div>
    <v-card-text class="pa-6">
      <!-- Loading Skeleton Form -->
      <div v-if="loading" class="pa-1">
        <!-- General Info Section -->
        <div class="d-flex align-center ga-2 mb-2">
          <v-skeleton-loader type="avatar" width="18" height="18" class="app-skel-cell" />
          <v-skeleton-loader type="heading" width="150" class="app-skel-cell" />
        </div>
        <v-row dense>
          <v-col cols="12" md="4" v-for="i in 2" :key="'cs-gen-' + i">
            <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input" />
          </v-col>
          <v-col cols="12" md="2" v-for="i in 2" :key="'cs-gen-sm-' + i">
            <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input" />
          </v-col>
        </v-row>
        <v-row dense class="mt-1">
          <v-col cols="12">
            <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input" />
          </v-col>
        </v-row>

        <v-divider class="my-4"></v-divider>

        <!-- Localization & TVA Section -->
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
          <div>
            <div class="d-flex align-center ga-2 mb-1">
              <v-skeleton-loader type="avatar" width="18" height="18" class="app-skel-cell" />
              <v-skeleton-loader type="heading" width="210" class="app-skel-cell" />
            </div>
            <v-skeleton-loader type="text" width="280" class="app-skel-cell" />
          </div>
          <v-skeleton-loader type="chip" width="110" class="app-skel-cell" />
        </div>
        <v-row dense class="mb-3">
          <v-col cols="12" md="5">
            <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input" />
          </v-col>
          <v-col cols="12" md="4">
            <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input" />
          </v-col>
          <v-col cols="12" md="3">
            <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input" />
          </v-col>
        </v-row>
        <v-skeleton-loader type="image" height="108" class="rounded-xl app-skel-transparent" />

        <v-divider class="my-4"></v-divider>

        <!-- Contact Section -->
        <div class="d-flex align-center ga-2 mb-2">
          <v-skeleton-loader type="avatar" width="18" height="18" class="app-skel-cell" />
          <v-skeleton-loader type="heading" width="160" class="app-skel-cell" />
        </div>
        <v-row dense>
          <v-col cols="12" md="4" v-for="i in 3" :key="'cs-contact-' + i">
            <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input mb-2" />
          </v-col>
        </v-row>

        <v-divider class="my-4"></v-divider>

        <!-- Support & Password Recovery Contact Skeleton -->
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
          <div>
            <div class="d-flex align-center ga-2 mb-1">
              <v-skeleton-loader type="avatar" width="18" height="18" class="app-skel-cell" />
              <v-skeleton-loader type="heading" width="230" class="app-skel-cell" />
            </div>
            <v-skeleton-loader type="text" width="300" class="app-skel-cell" />
          </div>
          <v-skeleton-loader type="chip" width="120" class="app-skel-cell" />
        </div>
        <v-row dense>
          <v-col cols="12" md="6" v-for="i in 4" :key="'cs-support-' + i">
            <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input mb-2" />
          </v-col>
        </v-row>
        <v-skeleton-loader type="image" height="96" class="rounded-xl app-skel-transparent mt-1" />

        <v-divider class="my-4"></v-divider>

        <!-- Banking Section Skeleton (5 fields: 6,6 + 6,3,3) -->
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
          <div class="d-flex align-center ga-2">
            <v-skeleton-loader type="avatar" width="18" height="18" class="app-skel-cell" />
            <v-skeleton-loader type="heading" width="160" class="app-skel-cell" />
          </div>
          <v-skeleton-loader type="chip" width="96" class="app-skel-cell" />
        </div>
        <v-row dense>
          <v-col cols="12" md="6" v-for="i in 2" :key="'cs-bank-r1-' + i">
            <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input mb-2" />
          </v-col>
          <v-col cols="12" md="6">
            <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input mb-2" />
          </v-col>
          <v-col cols="12" md="3">
            <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input mb-2" />
          </v-col>
          <v-col cols="12" md="3">
            <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input mb-2" />
          </v-col>
        </v-row>

        <v-divider class="my-4"></v-divider>

        <!-- Legal Info Section Skeleton (5 fields: 3,3,2,2,2) -->
        <div class="d-flex align-center ga-2 mb-2">
          <v-skeleton-loader type="avatar" width="18" height="18" class="app-skel-cell" />
          <v-skeleton-loader type="heading" width="150" class="app-skel-cell" />
        </div>
        <v-row dense>
          <v-col cols="12" md="3" v-for="i in 2" :key="'cs-legal-md3-' + i">
            <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input" />
          </v-col>
          <v-col cols="12" md="2" v-for="i in 3" :key="'cs-legal-md2-' + i">
            <v-skeleton-loader type="heading" height="40" class="rounded-lg app-skel-input" />
          </v-col>
        </v-row>

        <v-divider class="my-4"></v-divider>

        <!-- Logos Section -->
        <div class="d-flex align-center ga-2 mb-3">
          <v-skeleton-loader type="avatar" width="18" height="18" class="app-skel-cell" />
          <v-skeleton-loader type="heading" width="145" class="app-skel-cell" />
        </div>
        <v-row dense class="justify-center">
          <v-col cols="12" md="4" v-for="j in 3" :key="'cs-skel-logo-' + j" class="d-flex flex-column align-center text-center">
            <v-skeleton-loader type="text" width="130" class="app-skel-cell mx-auto mb-2" />
            <v-skeleton-loader type="image" height="160" class="rounded-xl app-skel-transparent w-100" style="max-width: 240px;" />
            <v-skeleton-loader type="button" width="240" height="32" class="app-skel-cell mx-auto mt-2" />
            <v-skeleton-loader type="text" width="180" class="app-skel-cell mx-auto mt-2" />
          </v-col>
        </v-row>

        <!-- Save Button Footer Skeleton -->
        <div class="d-flex justify-end mt-6">
          <v-skeleton-loader type="button" width="120" height="36" class="app-skel-cell" />
        </div>
      </div>

      <v-form v-else ref="form" @submit.prevent="save">
        <!-- Section: General -->
        <div class="text-subtitle-2 font-weight-bold mb-2 d-flex align-center"><v-icon size="18" color="#546E7A" class="mr-1">mdi-office-building</v-icon>{{ $t('general_info') }}</div>
        <v-row dense>
          <v-col cols="12" md="4"><v-text-field v-model="form.company_name" :label="$t('company_name')" prepend-inner-icon="mdi-domain" density="compact" variant="outlined" rounded="lg" color="#546E7A" hide-details></v-text-field></v-col>
          <v-col cols="12" md="4"><v-text-field v-model="form.director_name" :label="$t('director_name')" prepend-inner-icon="mdi-account-tie" density="compact" variant="outlined" rounded="lg" color="#546E7A" hide-details></v-text-field></v-col>
          <v-col cols="12" md="2"><v-select v-model="form.director_gender" :items="genderOptions" :label="$t('director_gender')" prepend-inner-icon="mdi-gender-male-female" density="compact" variant="outlined" rounded="lg" color="#546E7A" hide-details></v-select></v-col>
          <v-col cols="12" md="2"><v-text-field v-model="form.company_origin" :label="$t('company_origin')" prepend-inner-icon="mdi-earth" density="compact" variant="outlined" rounded="lg" color="#546E7A" hide-details></v-text-field></v-col>
        </v-row>
        <v-row dense class="mt-1">
          <v-col cols="12"><v-text-field v-model="form.company_address" :label="$t('company_address')" prepend-inner-icon="mdi-map-marker" density="compact" variant="outlined" rounded="lg" color="#546E7A" hide-details></v-text-field></v-col>
        </v-row>

        <v-divider class="my-4"></v-divider>

        <!-- Section: Localization & Moroccan TVA System -->
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
          <div>
            <div class="text-subtitle-2 font-weight-bold d-flex align-center">
              <v-icon size="18" color="#546E7A" class="mr-1">mdi-map-marker-radius</v-icon>
              {{ $t('company_localization_tva') }}
            </div>
            <div class="text-caption text-medium-emphasis">{{ $t('company_localization_tva_desc') }}</div>
          </div>
          <v-chip
            size="small"
            :color="liveFiscalContext.applies_tva ? '#546E7A' : 'success'"
            variant="tonal"
            class="font-weight-bold"
            :prepend-icon="liveFiscalContext.applies_tva ? 'mdi-percent-circle-outline' : 'mdi-shield-check-outline'"
          >
            {{ liveFiscalBadgeText }}
          </v-chip>
        </div>

        <v-row dense class="mb-3">
          <v-col cols="12" md="5">
            <v-combobox
              v-model="form.company_city"
              :items="normalizedMoroccanCities"
              item-title="city"
              item-value="city"
              :return-object="false"
              :label="$t('company_city')"
              prepend-inner-icon="mdi-city-variant-outline"
              density="compact"
              variant="outlined"
              rounded
              color="#546E7A"
              hide-details
              clearable
              @update:model-value="onCityChange"
            >
              <template #item="{ props: itemProps, item }">
                <v-list-item v-bind="itemProps" :title="item.raw.city" :subtitle="item.raw.region">
                  <template #append>
                    <v-chip
                      size="x-small"
                      :color="item.raw.applies_tva ? '#546E7A' : 'success'"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ item.raw.applies_tva ? `${item.raw.default_tva_rate ?? 20}% TVA` : '0% TVA' }}
                    </v-chip>
                  </template>
                </v-list-item>
              </template>
            </v-combobox>
          </v-col>

          <v-col cols="12" md="4">
            <v-select
              v-model="form.company_tva_regime"
              :items="tvaRegimeOptions"
              item-title="title"
              item-value="value"
              :label="$t('tva_regime')"
              prepend-inner-icon="mdi-scale-balance"
              density="compact"
              variant="outlined"
              rounded
              color="#546E7A"
              hide-details
              @update:model-value="onRegimeChange"
            ></v-select>
          </v-col>

          <v-col cols="12" md="3">
            <v-text-field
              :model-value="form.company_tva_regime === 'exempt_zero' ? 0 : form.company_tva_rate"
              @update:model-value="onCustomRateInput"
              :label="$t('tva_rate')"
              :placeholder="String(liveFiscalContext.default_tva_rate)"
              :disabled="form.company_tva_regime === 'exempt_zero'"
              type="number"
              min="0"
              max="100"
              step="0.5"
              suffix="%"
              prepend-inner-icon="mdi-percent-outline"
              density="compact"
              variant="outlined"
              rounded
              color="#546E7A"
              hide-details
              clearable
            ></v-text-field>
          </v-col>
        </v-row>

        <!-- Live Fiscal Preview Card -->
        <div class="fiscal-preview-card pa-3 rounded-xl">
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
            <div class="d-flex align-center ga-2">
              <v-icon size="18" :color="liveFiscalContext.applies_tva ? '#546E7A' : 'success'">
                {{ liveFiscalContext.applies_tva ? 'mdi-bank-check' : 'mdi-shield-star-outline' }}
              </v-icon>
              <span class="text-caption font-weight-bold text-uppercase" style="letter-spacing: .4px;">
                {{ $t('company_fiscal_preview') }}
              </span>
            </div>
            <div class="d-flex align-center flex-wrap ga-2">
              <v-chip
                size="x-small"
                :color="liveFiscalContext.applies_tva ? '#546E7A' : 'success'"
                variant="flat"
                class="font-weight-bold text-white"
              >
                {{ liveFiscalBadgeText }}
              </v-chip>
              <v-chip
                v-if="!liveFiscalContext.applies_tva"
                size="x-small"
                color="success"
                variant="tonal"
                class="font-weight-bold"
              >
                {{ $t('ht_equals_net') }}
              </v-chip>
              <template v-else>
                <v-chip size="x-small" color="#546E7A" variant="tonal" class="font-weight-bold">
                  {{ liveFiscalContext.default_tva_rate }}% / {{ liveFiscalContext.reduced_tva_rate }}%
                </v-chip>
                <v-chip size="x-small" color="#546E7A" variant="tonal" class="font-weight-medium">
                  {{ $t('export_zero_tva_note') }}
                </v-chip>
              </template>
            </div>
          </div>

          <div class="text-caption text-medium-emphasis mb-2">
            <strong>{{ $t('tva_auto_from_city', { city: liveFiscalContext.company_city }) }}:</strong>
            {{ liveFiscalContext.explanation }}
          </div>

          <v-divider class="my-2"></v-divider>

          <div class="text-caption font-weight-bold mb-1 d-flex align-center ga-1" style="color: #546E7A;">
            <v-icon size="14" color="#546E7A">mdi-book-open-variant-outline</v-icon>
            <span>{{ $t('moroccan_cities_tva_guide') }}</span>
          </div>
          <div class="d-flex flex-column ga-1 text-caption">
            <div class="d-flex align-center ga-2 flex-wrap">
              <v-icon size="14" color="success">mdi-check-decagram</v-icon>
              <span>{{ $t('no_tva_zone_cities') }}</span>
            </div>
            <div class="d-flex align-center ga-2 flex-wrap">
              <v-icon size="14" color="#546E7A">mdi-percent-outline</v-icon>
              <span>{{ $t('standard_tva_cities') }}</span>
            </div>
          </div>
        </div>

        <v-divider class="my-4"></v-divider>

        <!-- Section: Contact -->
        <div class="text-subtitle-2 font-weight-bold mb-2 d-flex align-center"><v-icon size="18" color="#546E7A" class="mr-1">mdi-phone</v-icon>{{ $t('contact_info') }}</div>
        <v-row dense>
          <v-col cols="12" md="4"><v-text-field v-model="form.phone_number" :label="$t('phone_number')" prepend-inner-icon="mdi-phone" density="compact" variant="outlined" rounded clearable color="#546E7A" hide-details="auto" class="mb-2"></v-text-field></v-col>
          <v-col cols="12" md="4"><v-text-field v-model="form.fax_number" :label="$t('fax_number')" prepend-inner-icon="mdi-fax" density="compact" variant="outlined" rounded clearable color="#546E7A" hide-details="auto" class="mb-2"></v-text-field></v-col>
          <v-col cols="12" md="4"><v-text-field v-model="form.email" :label="$t('email')" type="email" prepend-inner-icon="mdi-email-outline" density="compact" variant="outlined" rounded clearable color="#546E7A" hide-details="auto" class="mb-2"></v-text-field></v-col>
        </v-row>

        <v-divider class="my-4"></v-divider>

        <!-- Section: Support & Password Recovery Contact -->
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
          <div>
            <div class="text-subtitle-2 font-weight-bold d-flex align-center">
              <v-icon size="18" color="#546E7A" class="mr-1">mdi-lifebuoy</v-icon>
              {{ $t('support_contact_section') }}
            </div>
            <div class="text-caption text-medium-emphasis">{{ $t('support_contact_section_desc') }}</div>
          </div>
          <v-chip
            size="x-small"
            color="#546E7A"
            variant="tonal"
            class="font-weight-bold"
            prepend-icon="mdi-shield-lock-outline"
          >
            {{ liveSupportPreview.name }}
          </v-chip>
        </div>

        <v-row dense>
          <v-col cols="12" md="6">
            <v-text-field
              v-model="form.support_contact_name"
              :label="$t('support_contact_name')"
              placeholder="ELBACHIR NOUBAA"
              prepend-inner-icon="mdi-account-tie-voice-outline"
              density="compact"
              variant="outlined"
              rounded="lg"
              clearable
              color="#546E7A"
              hide-details="auto"
              class="mb-2"
            ></v-text-field>
          </v-col>
          <v-col cols="12" md="6">
            <v-text-field
              v-model="form.support_email"
              :label="$t('support_email')"
              type="email"
              placeholder="bachirvillamar@gmail.com"
              prepend-inner-icon="mdi-email-fast-outline"
              density="compact"
              variant="outlined"
              rounded="lg"
              clearable
              color="#546E7A"
              hide-details="auto"
              class="mb-2"
            ></v-text-field>
          </v-col>
          <v-col cols="12" md="6">
            <v-text-field
              v-model="form.support_phone"
              :label="$t('support_phone')"
              placeholder="+212 616-550828"
              prepend-inner-icon="mdi-phone-outline"
              density="compact"
              variant="outlined"
              rounded="lg"
              clearable
              color="#546E7A"
              hide-details="auto"
              class="mb-2"
            ></v-text-field>
          </v-col>
          <v-col cols="12" md="6">
            <v-text-field
              v-model="form.support_whatsapp"
              :label="$t('support_whatsapp')"
              placeholder="+212 616-550828"
              prepend-inner-icon="mdi-whatsapp"
              density="compact"
              variant="outlined"
              rounded="lg"
              clearable
              color="#546E7A"
              hide-details="auto"
              class="mb-2"
            ></v-text-field>
          </v-col>
        </v-row>

        <!-- Live Support Contact Preview Card (mirrors Forgot Password & Reset Email footer) -->
        <div class="support-preview-card pa-3 rounded-xl mt-1">
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
            <div class="d-flex align-center ga-2">
              <v-icon size="16" color="#546E7A">mdi-eye-outline</v-icon>
              <span class="text-caption font-weight-bold text-uppercase" style="letter-spacing: .4px; color: #546E7A;">
                {{ $t('support_preview_hint') }}
              </span>
            </div>
            <v-chip
              v-if="liveSupportPreview.email"
              size="x-small"
              color="#1565C0"
              variant="tonal"
              class="font-weight-bold"
              prepend-icon="mdi-email-outline"
            >
              {{ liveSupportPreview.email }}
            </v-chip>
          </div>

          <div class="support-preview-inner pa-3 rounded-xl d-flex flex-wrap align-center justify-space-between ga-3">
            <div class="d-flex align-center ga-3" style="min-width: 0;">
              <div class="support-preview-avatar">
                <span class="text-subtitle-2 font-weight-bold text-white">{{ supportContactInitials }}</span>
              </div>
              <div style="min-width: 0;">
                <div class="text-subtitle-2 font-weight-bold text-high-emphasis text-truncate">
                  {{ liveSupportPreview.name }}
                </div>
                <div class="d-flex align-center flex-wrap ga-3 text-caption text-medium-emphasis mt-1">
                  <span v-if="liveSupportPreview.phone" class="d-inline-flex align-center ga-1">
                    <v-icon size="14" color="#1565C0">mdi-phone-outline</v-icon>
                    <span>{{ liveSupportPreview.phone }}</span>
                  </span>
                  <span v-if="liveSupportPreview.whatsapp" class="d-inline-flex align-center ga-1">
                    <v-icon size="14" color="#25D366">mdi-whatsapp</v-icon>
                    <span>{{ liveSupportPreview.whatsapp }}</span>
                  </span>
                </div>
              </div>
            </div>

            <div class="d-flex align-center flex-wrap ga-2">
              <v-btn
                v-if="liveSupportPreview.whatsapp_url"
                :href="liveSupportPreview.whatsapp_url"
                target="_blank"
                rel="noopener noreferrer"
                size="small"
                variant="flat"
                color="#25D366"
                rounded="lg"
                prepend-icon="mdi-whatsapp"
                class="text-white font-weight-bold text-none"
              >
                {{ $t('contact_via_whatsapp') }}
              </v-btn>
              <v-btn
                v-if="liveSupportPreview.tel_url"
                :href="liveSupportPreview.tel_url"
                size="small"
                variant="tonal"
                color="#1565C0"
                rounded="lg"
                prepend-icon="mdi-phone-outline"
                class="font-weight-bold text-none"
              >
                {{ $t('call_support') }}
              </v-btn>
            </div>
          </div>
        </div>

        <v-divider class="my-4"></v-divider>

        <!-- Section: Banking -->
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
          <div class="text-subtitle-2 font-weight-bold d-flex align-center">
            <v-icon size="18" color="#546E7A" class="mr-1">mdi-bank</v-icon>
            {{ $t('banking_info') }}
          </div>
          <v-chip
            size="x-small"
            :color="ribDigitCount === 24 ? 'success' : (form.bank_account_number ? '#546E7A' : 'grey')"
            variant="tonal"
            class="font-weight-bold"
          >
            <v-icon start size="12">{{ ribDigitCount === 24 ? 'mdi-check-decagram' : 'mdi-credit-card-outline' }}</v-icon>
            {{ form.bank_account_number ? `${ribDigitCount}/24 ${$t('digits')}` : $t('rib_24_digits_short') }}
          </v-chip>
        </div>
        <v-row dense>
          <v-col cols="12" md="6">
            <v-combobox
              v-model="form.bank_name"
              :items="bankNameOptions"
              :label="$t('bank_name')"
              prepend-inner-icon="mdi-bank"
              density="compact"
              variant="outlined"
              rounded
              clearable
              color="#546E7A"
              :loading="bankNameStore.loading"
              hide-details="auto"
              class="mb-2"
            ></v-combobox>
          </v-col>
          <v-col cols="12" md="6">
            <v-text-field
              v-model="form.bank_agency"
              :label="$t('bank_agency')"
              prepend-inner-icon="mdi-source-branch"
              density="compact"
              variant="outlined"
              rounded
              clearable
              color="#546E7A"
              hide-details="auto"
              class="mb-2"
            ></v-text-field>
          </v-col>
          <v-col cols="12" md="6">
            <v-text-field
              v-model="form.bank_account_number"
              :label="$t('bank_account_number_rib')"
              :hint="$t('rib_24_digits_hint')"
              persistent-hint
              prepend-inner-icon="mdi-credit-card-outline"
              density="compact"
              variant="outlined"
              rounded
              clearable
              color="#546E7A"
              hide-details="auto"
              class="mb-2"
            >
              <template v-if="form.bank_account_number" #append-inner>
                <v-chip
                  size="x-small"
                  :color="ribDigitCount === 24 ? 'success' : '#546E7A'"
                  variant="tonal"
                  class="font-weight-bold mr-1"
                >
                  {{ ribDigitCount }}/24
                </v-chip>
              </template>
            </v-text-field>
          </v-col>
          <v-col cols="12" md="3">
            <v-text-field
              v-model="form.iban"
              :label="$t('iban')"
              prepend-inner-icon="mdi-earth"
              density="compact"
              variant="outlined"
              rounded
              clearable
              color="#546E7A"
              hide-details="auto"
              class="mb-2"
            ></v-text-field>
          </v-col>
          <v-col cols="12" md="3">
            <v-text-field
              v-model="form.swift_code"
              :label="$t('swift_code')"
              prepend-inner-icon="mdi-bank-transfer"
              density="compact"
              variant="outlined"
              rounded
              clearable
              color="#546E7A"
              hide-details="auto"
              class="mb-2"
            ></v-text-field>
          </v-col>
        </v-row>

        <v-divider class="my-4"></v-divider>

        <!-- Section: Legal -->
        <div class="text-subtitle-2 font-weight-bold mb-2 d-flex align-center"><v-icon size="18" color="#546E7A" class="mr-1">mdi-gavel</v-icon>{{ $t('legal_info') }}</div>
        <v-row dense>
          <v-col cols="12" md="3"><v-text-field v-model="form.capital" :label="$t('capital')" prepend-inner-icon="mdi-cash-multiple" density="compact" variant="outlined" rounded="lg" color="#546E7A" hide-details></v-text-field></v-col>
          <v-col cols="12" md="3"><v-text-field v-model="form.ice" :label="$t('ice')" prepend-inner-icon="mdi-card-account-details-outline" density="compact" variant="outlined" rounded="lg" color="#546E7A" hide-details></v-text-field></v-col>
          <v-col cols="12" md="2"><v-text-field v-model="form.rc" :label="$t('rc')" prepend-inner-icon="mdi-file-certificate-outline" density="compact" variant="outlined" rounded="lg" color="#546E7A" hide-details></v-text-field></v-col>
          <v-col cols="12" md="2"><v-text-field v-model="form.cnss" :label="$t('cnss')" prepend-inner-icon="mdi-shield-check-outline" density="compact" variant="outlined" rounded="lg" color="#546E7A" hide-details></v-text-field></v-col>
          <v-col cols="12" md="2"><v-text-field v-model="form.tva_number" :label="$t('tva_number')" prepend-inner-icon="mdi-percent-outline" density="compact" variant="outlined" rounded="lg" color="#546E7A" hide-details></v-text-field></v-col>
        </v-row>

        <v-divider class="my-4"></v-divider>

        <!-- Section: Logos -->
        <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center"><v-icon size="18" color="#546E7A" class="mr-1">mdi-image</v-icon>{{ $t('company_logos') }}</div>
        <v-row dense class="justify-center">
          <!-- Logo Invoice -->
          <v-col cols="12" md="4" class="d-flex flex-column align-center text-center">
            <div class="logo-label">{{ $t('logo_invoice') }}</div>
            <div
              class="logo-dropzone"
              :class="{ 'logo-dropzone-dragover': dragOver.logo_invoice, 'logo-dropzone-has-image': logoInvoiceUrl }"
              @click="triggerFileInput('logo_invoice')"
              @dragover.prevent="dragOver.logo_invoice = true"
              @dragleave.prevent="dragOver.logo_invoice = false"
              @drop.prevent="onDrop($event, 'logo_invoice')"
            >
              <!-- Loading spinner -->
              <div v-if="uploading.logo_invoice" class="logo-dropzone-loading">
                <v-progress-circular indeterminate color="#546E7A" size="32" width="3"></v-progress-circular>
              </div>
              <!-- Image preview -->
              <template v-else-if="logoInvoiceUrl">
                <img :src="logoInvoiceUrl" class="logo-preview-img" alt="Logo Invoice" />
                <div class="logo-overlay">
                  <v-btn icon size="x-small" variant="flat" color="error" @click.stop="removeLogo('logo_invoice')">
                    <v-icon size="16">mdi-close</v-icon>
                  </v-btn>
                </div>
              </template>
              <!-- Placeholder -->
              <template v-else>
                <v-icon size="44" class="logo-placeholder-icon">mdi-image-off-outline</v-icon>
                <div class="logo-placeholder-text">{{ $t('drag_drop_or_click') }}</div>
              </template>
              <input type="file" ref="fileInput_logo_invoice" accept="image/*" style="display:none" @change="onFileSelected($event, 'logo_invoice')" />
            </div>
            <div class="d-flex align-center justify-center ga-2 mt-2 w-100" style="max-width: 240px;">
              <v-btn
                size="small"
                variant="outlined"
                rounded
                color="#546E7A"
                prepend-icon="mdi-upload"
                class="text-none flex-grow-1"
                @click="triggerFileInput('logo_invoice')"
              >
                {{ $t('upload') }}
              </v-btn>
              <v-btn
                v-if="logoInvoiceUrl"
                size="small"
                variant="tonal"
                rounded
                color="error"
                icon="mdi-delete-outline"
                @click.stop="removeLogo('logo_invoice')"
                :title="$t('remove')"
              ></v-btn>
            </div>
            <div class="logo-helper-hint mt-2 text-center" style="max-width: 240px;">
              {{ $t('logo_invoice_hint') }}
            </div>
          </v-col>

          <!-- Logo Invoice Body -->
          <v-col cols="12" md="4" class="d-flex flex-column align-center text-center">
            <div class="logo-label">{{ $t('logo_invoice_body') }}</div>
            <div
              class="logo-dropzone"
              :class="{ 'logo-dropzone-dragover': dragOver.logo_invoice_body, 'logo-dropzone-has-image': logoInvoiceBodyUrl }"
              @click="triggerFileInput('logo_invoice_body')"
              @dragover.prevent="dragOver.logo_invoice_body = true"
              @dragleave.prevent="dragOver.logo_invoice_body = false"
              @drop.prevent="onDrop($event, 'logo_invoice_body')"
            >
              <div v-if="uploading.logo_invoice_body" class="logo-dropzone-loading">
                <v-progress-circular indeterminate color="#546E7A" size="32" width="3"></v-progress-circular>
              </div>
              <template v-else-if="logoInvoiceBodyUrl">
                <img :src="logoInvoiceBodyUrl" class="logo-preview-img" alt="Logo Invoice Body" />
                <div class="logo-overlay">
                  <v-btn icon size="x-small" variant="flat" color="error" @click.stop="removeLogo('logo_invoice_body')">
                    <v-icon size="16">mdi-close</v-icon>
                  </v-btn>
                </div>
              </template>
              <template v-else>
                <v-icon size="44" class="logo-placeholder-icon">mdi-image-off-outline</v-icon>
                <div class="logo-placeholder-text">{{ $t('drag_drop_or_click') }}</div>
              </template>
              <input type="file" ref="fileInput_logo_invoice_body" accept="image/*" style="display:none" @change="onFileSelected($event, 'logo_invoice_body')" />
            </div>
            <div class="d-flex align-center justify-center ga-2 mt-2 w-100" style="max-width: 240px;">
              <v-btn
                size="small"
                variant="outlined"
                rounded
                color="#546E7A"
                prepend-icon="mdi-upload"
                class="text-none flex-grow-1"
                @click="triggerFileInput('logo_invoice_body')"
              >
                {{ $t('upload') }}
              </v-btn>
              <v-btn
                v-if="logoInvoiceBodyUrl"
                size="small"
                variant="tonal"
                rounded
                color="error"
                icon="mdi-delete-outline"
                @click.stop="removeLogo('logo_invoice_body')"
                :title="$t('remove')"
              ></v-btn>
            </div>
            <div class="logo-helper-hint mt-2 text-center" style="max-width: 240px;">
              {{ $t('logo_invoice_body_hint') }}
            </div>
          </v-col>

          <!-- Invoice Header & Footer Image -->
          <v-col cols="12" md="4" class="d-flex flex-column align-center text-center">
            <div class="logo-label">{{ $t('invoice_header_image') }}</div>
            <div
              class="logo-dropzone"
              :class="{ 'logo-dropzone-dragover': dragOver.invoice_header_image, 'logo-dropzone-has-image': invoiceHeaderImageUrl }"
              @click="triggerFileInput('invoice_header_image')"
              @dragover.prevent="dragOver.invoice_header_image = true"
              @dragleave.prevent="dragOver.invoice_header_image = false"
              @drop.prevent="onDrop($event, 'invoice_header_image')"
            >
              <div v-if="uploading.invoice_header_image" class="logo-dropzone-loading">
                <v-progress-circular indeterminate color="#546E7A" size="32" width="3"></v-progress-circular>
              </div>
              <template v-else-if="invoiceHeaderImageUrl">
                <div class="invoice-header-img-preview-wrap">
                  <img :src="invoiceHeaderImageUrl" class="logo-preview-img logo-preview-header-img" alt="Invoice Header Image" />
                </div>
                <div class="logo-overlay">
                  <v-btn icon size="x-small" variant="flat" color="error" @click.stop="removeLogo('invoice_header_image')">
                    <v-icon size="16">mdi-close</v-icon>
                  </v-btn>
                </div>
              </template>
              <template v-else>
                <v-icon size="44" class="logo-placeholder-icon">mdi-image-plus-outline</v-icon>
                <div class="logo-placeholder-text">{{ $t('drag_drop_or_click_header_image') }}</div>
              </template>
              <input type="file" ref="fileInput_invoice_header_image" accept="image/*" style="display:none" @change="onFileSelected($event, 'invoice_header_image')" />
            </div>
            <div class="d-flex align-center justify-center ga-2 mt-2 w-100" style="max-width: 240px;">
              <v-btn
                size="small"
                variant="outlined"
                rounded
                color="#546E7A"
                prepend-icon="mdi-upload"
                class="text-none flex-grow-1"
                @click="triggerFileInput('invoice_header_image')"
              >
                {{ $t('choose_header_image') }}
              </v-btn>
              <v-btn
                v-if="invoiceHeaderImageUrl"
                size="small"
                variant="tonal"
                rounded
                color="error"
                icon="mdi-delete-outline"
                @click.stop="removeLogo('invoice_header_image')"
                :title="$t('remove')"
              ></v-btn>
            </div>
            <div class="logo-helper-hint mt-2 text-center" style="max-width: 240px;">
              {{ $t('invoice_header_image_hint') }}
            </div>
          </v-col>
        </v-row>

        <div class="d-flex justify-end mt-6"><v-btn color="#546E7A" rounded="lg" prepend-icon="mdi-content-save" :loading="saving" @click="save">{{ $t('save') }}</v-btn></div>
      </v-form>
    </v-card-text>

    <!-- Summary Snackbar (Rule 5: Countdown style) -->
    <v-snackbar
      v-model="snack.show"
      :timeout="snack.timeout"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="360"
      max-width="440"
      class="summary-snackbar"
      @update:model-value="val => { if (!val) closeSnackbar(); }"
    >
      <v-progress-linear
        :model-value="snack.progress"
        :color="snack.color === 'error' ? 'error' : '#546E7A'"
        height="3"
        class="mb-2"
        rounded
      />
      <div class="d-flex align-center justify-space-between ga-2 mb-2">
        <div class="d-flex align-center">
          <v-icon :icon="snack.icon" :color="snack.color === 'error' ? 'error' : 'success'" class="mr-2" />
          <span class="text-subtitle-1 font-weight-bold">{{ snack.title || snack.msg }}</span>
        </div>
        <v-chip v-if="snack.isRemote" size="x-small" color="#546E7A" variant="flat" class="font-weight-bold text-white">
          <v-icon start size="12">mdi-access-point</v-icon>
          {{ $t('realtime_update') }}
        </v-chip>
      </div>
      <template v-if="snack.details && snack.details.length">
        <v-divider class="mb-2" />
        <div class="d-flex flex-column ga-1 text-body-2">
          <div v-for="(row, rIdx) in snack.details" :key="'cs-snack-' + rIdx" class="d-flex align-center justify-space-between ga-2">
            <span class="text-medium-emphasis d-flex align-center ga-1">
              <v-icon size="14" :color="row.color || '#546E7A'">{{ row.icon }}</v-icon>
              {{ row.label }}:
            </span>
            <strong :class="row.valueClass">{{ row.value }}</strong>
          </div>
        </div>
      </template>
      <template v-else-if="snack.title && snack.msg && snack.title !== snack.msg">
        <div class="text-body-2 text-medium-emphasis">{{ snack.msg }}</div>
      </template>
      <template #actions>
        <v-btn icon="mdi-close" variant="text" size="small" @click="closeSnackbar" />
      </template>
    </v-snackbar>
  </v-card>
</template>

<script>
import axios from 'axios';
import { useCompanySettings, buildFiscalContext, buildSupportContact } from '@/stores/CompanySettings';
import { useBankName } from '@/stores/BankName';
import { useAuth } from '@/stores/Auth';
import mitt from '@/plugins/mitt';
import { extractWsPayload } from '@/utils/wsTablePatch.js';

export default {
  name: 'CompanySettingsPage',
  data() {
    return {
      form: {
        company_name: '',
        director_name: '',
        director_gender: 'male',
        company_city: '',
        company_origin: '',
        company_address: '',
        company_tva_regime: 'auto',
        company_tva_rate: '',
        swift_code: '',
        phone_number: '',
        fax_number: '',
        email: '',
        support_contact_name: '',
        support_phone: '',
        support_whatsapp: '',
        support_email: '',
        bank_name: '',
        bank_agency: '',
        bank_account_number: '',
        iban: '',
        capital: '',
        ice: '',
        rc: '',
        cnss: '',
        tva_number: '',
      },
      logoInvoiceUrl: '', logoInvoiceBodyUrl: '', invoiceHeaderImageUrl: '',
      loading: false,
      saving: false,
      snack: { show: false, title: '', msg: '', details: [], color: 'success', icon: 'mdi-check-circle', timeout: 8000, progress: 100, isRemote: false },
      snackTimer: null,
      _isActive: true,
      genderOptions: [{ title: this.$t('male'), value: 'male' }, { title: this.$t('female'), value: 'female' }],
      csStore: useCompanySettings(),
      bankNameStore: useBankName(),
      dragOver: { logo_invoice: false, logo_invoice_body: false, invoice_header_image: false },
      uploading: { logo_invoice: false, logo_invoice_body: false, invoice_header_image: false },
    };
  },
  computed: {
    auth() {
      return useAuth();
    },
    liveSupportPreview() {
      return buildSupportContact(this.form);
    },
    supportContactInitials() {
      const parts = String(this.liveSupportPreview.name || 'S').trim().split(/\s+/).filter(Boolean);
      if (parts.length >= 2) {
        return (parts[0][0] + parts[1][0]).toUpperCase();
      }
      return String(parts[0] || 'S').slice(0, 2).toUpperCase();
    },
    bankNameOptions() {
      return (this.bankNameStore.list || []).map(b => b.name).filter(Boolean);
    },
    ribDigitCount() {
      return String(this.form.bank_account_number || '').replace(/\s+/g, '').replace(/[^0-9]/g, '').length;
    },
    normalizedMoroccanCities() {
      return (this.csStore.moroccanCities || [])
        .map(item => ({
          ...item,
          city: item.city || item.name || '',
        }))
        .filter(item => Boolean(item.city));
    },
    tvaRegimeOptions() {
      return [
        { title: this.$t('tva_regime_auto'), value: 'auto' },
        { title: this.$t('tva_regime_exempt_zero'), value: 'exempt_zero' },
        { title: this.$t('tva_regime_standard'), value: 'standard_tva' },
      ];
    },
    liveFiscalContext() {
      return buildFiscalContext(this.form, this.normalizedMoroccanCities);
    },
    liveFiscalBadgeText() {
      const fc = this.liveFiscalContext;
      return fc.applies_tva
        ? this.$t('tva_applied_badge', { city: fc.company_city, rate: fc.default_tva_rate })
        : this.$t('tva_exempt_badge', { city: fc.company_city });
    },
  },
  watch: {
    'csStore.settings': {
      deep: true,
      handler(val) {
        if (val && Object.keys(val).length > 0 && !this.saving) {
          this.populateForm(val);
        }
      },
    },
  },
  mounted() {
    this._isActive = true;
    this.loadFromStore();
    this.bankNameStore.fetchAll();
    mitt.on('model-changed', this._onCompanySettingsWs);
  },
  activated() {
    this._isActive = true;
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    if (this.snackTimer) clearInterval(this.snackTimer);
    mitt.off('model-changed', this._onCompanySettingsWs);
  },
  methods: {
    onCityChange(val) {
      const cityStr = typeof val === 'object' && val !== null
        ? (val.city || val.name || '')
        : String(val || '');
      this.form.company_city = cityStr;
      if (cityStr.trim()) {
        this.form.company_origin = cityStr.trim();
      }
    },
    onRegimeChange(val) {
      if (val === 'exempt_zero') {
        this.form.company_tva_rate = '';
      }
    },
    onCustomRateInput(val) {
      if (val === null || val === undefined || val === '') {
        this.form.company_tva_rate = '';
        return;
      }
      const num = Math.max(0, Math.min(100, Number(val)));
      this.form.company_tva_rate = Number.isFinite(num) ? String(num) : '';
    },
    regimeDisplayLabel(mode) {
      if (mode === 'exempt_zero') return this.$t('tva_regime_exempt_zero');
      if (mode === 'standard_tva') return this.$t('tva_regime_standard');
      return this.$t('tva_regime_auto');
    },
    startSnackbarCountdown(timeoutMs = 8000) {
      if (this.snackTimer) clearInterval(this.snackTimer);
      this.snack.timeout = timeoutMs;
      this.snack.progress = 100;
      this.snack.show = true;
      const stepMs = 50;
      const decrement = 100 / (timeoutMs / stepMs);
      this.snackTimer = setInterval(() => {
        this.snack.progress = Math.max(0, this.snack.progress - decrement);
        if (this.snack.progress <= 0) {
          clearInterval(this.snackTimer);
          this.snack.show = false;
        }
      }, stepMs);
    },
    _onCompanySettingsWs(d) {
      if (!d) return;
      const { model, recordData, isLocal } = extractWsPayload(d);
      if (model !== 'CompanySetting') return;
      if (recordData && typeof recordData === 'object') {
        this.csStore.setSettings(recordData);
        if (!this.saving) {
          this.populateForm(this.csStore.getSettings);
        }
      }
      const actorId = Number(d.actor_id || d.user_id || 0);
      const myId = Number(this.auth.user?.id || 0);
      if (!isLocal && this._isActive && !this.saving && (!actorId || actorId !== myId)) {
        this.showFiscalSummarySnackbar(this.csStore.fiscalContext, true);
      }
    },
    showSnackbar(msg, color = 'success', icon = 'mdi-check-circle') {
      this.snack.title = msg;
      this.snack.msg = msg;
      this.snack.details = [];
      this.snack.color = color;
      this.snack.icon = icon;
      this.snack.isRemote = false;
      this.startSnackbarCountdown(8000);
    },
    showFiscalSummarySnackbar(fiscalContext, isRemote = false) {
      const fc = fiscalContext || this.liveFiscalContext;
      const badgeText = fc.applies_tva
        ? this.$t('tva_applied_badge', { city: fc.company_city, rate: fc.default_tva_rate })
        : this.$t('tva_exempt_badge', { city: fc.company_city });
      this.snack.title = this.$t('company_fiscal_updated');
      this.snack.msg = '';
      this.snack.color = 'success';
      this.snack.icon = 'mdi-check-circle';
      this.snack.isRemote = Boolean(isRemote);
      const details = [
        { icon: 'mdi-city-variant-outline', label: this.$t('company_city'), value: fc.company_city, color: '#546E7A' },
        { icon: 'mdi-scale-balance', label: this.$t('tva_regime'), value: this.regimeDisplayLabel(fc.regime_mode), color: '#546E7A' },
        { icon: 'mdi-percent-outline', label: this.$t('tva_rate'), value: `${fc.default_tva_rate}%`, color: fc.applies_tva ? '#546E7A' : 'success', valueClass: fc.applies_tva ? '' : 'text-success' },
        { icon: 'mdi-shield-check-outline', label: this.$t('badge'), value: badgeText, color: fc.applies_tva ? '#546E7A' : 'success', valueClass: fc.applies_tva ? '' : 'text-success' },
      ];
      const supportSummary = [this.liveSupportPreview.name, this.liveSupportPreview.phone].filter(Boolean).join(' • ');
      if (supportSummary) {
        details.push({ icon: 'mdi-lifebuoy', label: this.$t('support_contact_section'), value: supportSummary, color: '#546E7A' });
      }
      const bankSummary = [this.form.bank_name, this.form.bank_agency, this.form.bank_account_number].filter(Boolean).join(' • ');
      if (bankSummary) {
        details.push({ icon: 'mdi-bank-outline', label: this.$t('banking_info'), value: bankSummary, color: '#546E7A' });
      }
      this.snack.details = details;
      this.startSnackbarCountdown(8000);
    },
    closeSnackbar() {
      if (this.snackTimer) clearInterval(this.snackTimer);
      this.snack.show = false;
    },
    /**
     * Load form from cached Pinia store (populated at auth/page-load).
     * Falls back to API if the store is empty.
     */
    loadFromStore() {
      const s = this.csStore.getSettings;
      if (s && Object.keys(s).length > 0) {
        this.populateForm(s);
        if (s.support_contact_name === undefined) {
          this.fetchSettings(true);
        }
      } else {
        this.fetchSettings(false);
      }
    },
    populateForm(s) {
      Object.keys(this.form).forEach(k => {
        if (k === 'company_tva_regime') {
          this.form.company_tva_regime = s.company_tva_regime || 'auto';
        } else if (k === 'company_tva_rate') {
          this.form.company_tva_rate = s.company_tva_rate !== null && s.company_tva_rate !== undefined ? String(s.company_tva_rate) : '';
        } else if (k === 'company_city') {
          this.form.company_city = s.company_city || s.company_origin || this.csStore.companyCity || '';
        } else if (s[k] !== undefined) {
          this.form[k] = s[k] || '';
        }
      });
      if (!this.form.company_origin && this.form.company_city) {
        this.form.company_origin = this.form.company_city;
      }
      this.logoInvoiceUrl = s.logo_invoice_url || '';
      this.logoInvoiceBodyUrl = s.logo_invoice_body_url || '';
      this.invoiceHeaderImageUrl = s.invoice_header_image_url || '';
    },
    async fetchSettings(silent = false) {
      if (!silent) this.loading = true;
      try {
        const r = await axios.get('/api/company-settings');
        const s = r.data.settings || {};
        this.csStore.setSettings(r.data);
        this.populateForm(s);
      } catch(e) { console.error(e); }
      finally {
        if (!silent) this.loading = false;
      }
    },
    async save() {
      this.saving = true;
      try {
        const cityStr = typeof this.form.company_city === 'object' && this.form.company_city !== null
          ? (this.form.company_city.city || this.form.company_city.name || '')
          : String(this.form.company_city || '').trim();
        const originStr = String(this.form.company_origin || '').trim() || cityStr;
        const bankNameStr = typeof this.form.bank_name === 'object' && this.form.bank_name !== null
          ? String(this.form.bank_name.value || this.form.bank_name.title || '').trim()
          : String(this.form.bank_name || '').trim();
        const payload = {
          ...this.form,
          support_contact_name: String(this.form.support_contact_name || '').trim() || null,
          support_phone: String(this.form.support_phone || '').trim() || null,
          support_whatsapp: String(this.form.support_whatsapp || '').trim() || null,
          support_email: String(this.form.support_email || '').trim() || null,
          bank_name: bankNameStr,
          bank_agency: String(this.form.bank_agency || '').trim(),
          bank_account_number: String(this.form.bank_account_number || '').trim(),
          iban: String(this.form.iban || '').trim().toUpperCase(),
          swift_code: String(this.form.swift_code || '').trim().toUpperCase(),
          company_city: cityStr,
          company_origin: originStr,
          company_tva_regime: this.form.company_tva_regime || 'auto',
          company_tva_rate: (this.form.company_tva_regime === 'exempt_zero' || this.form.company_tva_rate === '' || this.form.company_tva_rate === null)
            ? null
            : Number(this.form.company_tva_rate),
        };
        const r = await axios.put('/api/company-settings', payload);
        const updatedSettings = r.data.settings || {};
        // Update local Pinia store cache with full payload (settings + fiscal_context + moroccan_cities)
        this.csStore.setSettings(r.data);
        this.populateForm(updatedSettings);
        this.showFiscalSummarySnackbar(r.data.fiscal_context || this.csStore.fiscalContext);
      } catch(e) {
        const msg = e.response?.data?.message || this.$t('error_occurred');
        this.showSnackbar(msg, 'error', 'mdi-alert-circle');
      }
      this.saving = false;
    },

    // ── Logo upload helpers ──
    triggerFileInput(type) {
      const ref = this.$refs[`fileInput_${type}`];
      if (ref) ref.click();
    },
    onFileSelected(event, type) {
      const file = event.target.files[0];
      if (file) this.uploadLogo(type, file);
      // Reset input so re-selecting the same file triggers change
      event.target.value = '';
    },
    onDrop(event, type) {
      this.dragOver[type] = false;
      const file = event.dataTransfer.files[0];
      if (file && file.type.startsWith('image/')) {
        this.uploadLogo(type, file);
      }
    },
    async uploadLogo(type, file) {
      this.uploading[type] = true;
      const fd = new FormData();
      fd.append('logo', file);
      fd.append('logo_type', type);
      try {
        const r = await axios.post('/api/company-settings/upload-logo', fd, { headers: { 'Content-Type': 'multipart/form-data' } });
        if (type === 'logo_invoice') this.logoInvoiceUrl = r.data.url;
        else if (type === 'logo_invoice_body') this.logoInvoiceBodyUrl = r.data.url;
        else if (type === 'invoice_header_image') this.invoiceHeaderImageUrl = r.data.url;
        // Update the Pinia store with the new logo URL
        this.csStore.setSettings({ [`${type}_url`]: r.data.url, [`${type}_path`]: r.data.path });
        this.showSnackbar(
          type === 'invoice_header_image' ? this.$t('invoice_header_image_uploaded') : this.$t('logo_uploaded'),
          'success',
          'mdi-check-circle'
        );
      } catch(e) {
        this.showSnackbar(this.$t('error_occurred'), 'error', 'mdi-alert-circle');
      }
      this.uploading[type] = false;
    },
    async removeLogo(type) {
      try {
        await axios.delete(`/api/company-settings/logo/${type}`);
        if (type === 'logo_invoice') this.logoInvoiceUrl = '';
        else if (type === 'logo_invoice_body') this.logoInvoiceBodyUrl = '';
        else if (type === 'invoice_header_image') this.invoiceHeaderImageUrl = '';
        this.csStore.setSettings({ [`${type}_url`]: '', [`${type}_path`]: '' });
        this.showSnackbar(this.$t('logo_removed'), 'success', 'mdi-check-circle');
      } catch(e) {
        this.showSnackbar(this.$t('error_occurred'), 'error', 'mdi-alert-circle');
      }
    },
  },
};
</script>

<style scoped>
.cs-card{border-radius:20px!important;overflow:visible;font-family:'Inter',sans-serif}
.cs-hero{background:linear-gradient(135deg,#37474F 0%,#546E7A 40%,#78909C 100%);border-radius:inherit;border-bottom-left-radius:0;border-bottom-right-radius:0;height:100px}
.cs-hero-inner{position:relative;z-index:1;padding:22px 26px;color:#fff}
.cs-hero-icon{width:52px;height:52px;border-radius:14px;background:rgba(255,255,255,.18);backdrop-filter:blur(6px);display:flex;align-items:center;justify-content:center;border:1px solid rgba(255,255,255,.15)}
.cs-hero-title{font-size:19px;font-weight:800;letter-spacing:.3px}
.fiscal-preview-card{border:1px solid rgba(84,110,122,.22);background:rgba(84,110,122,.04)}
.support-preview-card {
  border: 1px solid rgba(84, 110, 122, 0.24);
  background: rgba(84, 110, 122, 0.04);
}
.support-preview-inner {
  border: 1px solid rgba(var(--v-theme-on-surface), 0.09);
  background: rgb(var(--v-theme-surface));
  transition: border-color 0.2s ease, box-shadow 0.2s ease;
}
.support-preview-inner:hover {
  border-color: rgba(84, 110, 122, 0.35);
  box-shadow: 0 4px 14px rgba(84, 110, 122, 0.08);
}
.support-preview-avatar {
  width: 44px;
  height: 44px;
  border-radius: 12px;
  background: linear-gradient(135deg, #0D47A1 0%, #1565C0 55%, #546E7A 100%);
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  box-shadow: 0 3px 10px rgba(21, 101, 192, 0.25);
}

/* ── Logo Dropzone ── */
.logo-label {
  font-size: 12px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: .4px;
  color: #546E7A;
  margin-bottom: 8px;
  text-align: center;
  min-height: 20px;
  display: flex;
  align-items: center;
  justify-content: center;
}

.logo-dropzone {
  position: relative;
  width: 100%;
  max-width: 240px;
  height: 160px;
  border: 2px dashed rgba(84, 110, 122, 0.5);
  border-radius: 16px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  transition: all 0.25s ease;
  background: rgba(84, 110, 122, 0.03);
  overflow: hidden;
  box-sizing: border-box;
  margin: 0 auto;
}

.logo-dropzone:hover {
  border-color: rgba(84, 110, 122, 0.8);
  background: rgba(84, 110, 122, 0.06);
  transform: translateY(-2px);
  box-shadow: 0 4px 16px rgba(84, 110, 122, 0.12);
}

.logo-dropzone-dragover {
  border-color: #546E7A !important;
  background: rgba(84, 110, 122, 0.1) !important;
  box-shadow: 0 0 0 4px rgba(84, 110, 122, 0.15) !important;
  transform: scale(1.02);
}

.logo-dropzone-has-image {
  border-style: solid;
  border-color: rgba(84, 110, 122, 0.2);
}

.logo-dropzone-has-image:hover {
  border-color: rgba(84, 110, 122, 0.4);
}

/* Placeholder icon + text */
.logo-placeholder-icon {
  color: rgba(84, 110, 122, 0.25);
  transition: color 0.2s ease;
}
.logo-dropzone:hover .logo-placeholder-icon {
  color: rgba(84, 110, 122, 0.45);
}
.logo-placeholder-text {
  font-size: 11px;
  color: rgba(84, 110, 122, 0.45);
  margin-top: 6px;
  text-align: center;
  line-height: 1.3;
  padding: 0 12px;
  font-weight: 500;
}
.logo-dropzone:hover .logo-placeholder-text {
  color: rgba(84, 110, 122, 0.7);
}

/* Image preview */
.logo-preview-img {
  width: 100%;
  height: 100%;
  max-width: 100%;
  max-height: 100%;
  object-fit: contain;
  padding: 10px;
  transition: opacity 0.2s ease;
}

/* Header image preview container styled with deep invoice theme contrast */
.invoice-header-img-preview-wrap {
  width: 100%;
  height: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  background: linear-gradient(135deg, #01579B 0%, #006064 100%);
  border-radius: 12px;
  padding: 8px 12px;
}

.logo-preview-header-img {
  width: 100%;
  height: 100%;
  object-fit: contain;
  padding: 0;
}

.logo-helper-hint {
  font-size: 11px;
  color: rgba(84, 110, 122, 0.75);
  line-height: 1.35;
  text-align: center;
  min-height: 34px;
  display: flex;
  align-items: center;
  justify-content: center;
}

/* Hover overlay with remove button */
.logo-overlay {
  position: absolute;
  inset: 0;
  background: rgba(0, 0, 0, 0.35);
  backdrop-filter: blur(2px);
  display: flex;
  align-items: center;
  justify-content: center;
  opacity: 0;
  transition: opacity 0.25s ease;
  border-radius: 14px;
}
.logo-dropzone:hover .logo-overlay {
  opacity: 1;
}

/* Loading spinner */
.logo-dropzone-loading {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  height: 100%;
}
.app-skel-cell :deep(.v-skeleton-loader__avatar) {
  width: 100% !important;
  height: 100% !important;
  min-width: 0 !important;
  min-height: 0 !important;
  max-width: 100% !important;
  max-height: 100% !important;
}
.app-skel-cell :deep(.v-skeleton-loader__chip) {
  width: 100% !important;
  max-width: 100% !important;
  height: 22px !important;
  border-radius: 999px !important;
}
.app-skel-cell :deep(.v-skeleton-loader__button) {
  width: 100% !important;
  max-width: 100% !important;
  height: 100% !important;
  border-radius: 8px !important;
}
.app-skel-cell :deep(.v-skeleton-loader__heading) {
  height: 18px !important;
  border-radius: 6px !important;
}
.app-skel-cell :deep(.v-skeleton-loader__text) {
  height: 12px !important;
  border-radius: 6px !important;
}
.app-skel-input :deep(.v-skeleton-loader__heading) {
  margin: 0 !important;
  width: 100% !important;
  max-width: 100% !important;
  height: 100% !important;
  border-radius: inherit !important;
}
.app-skel-transparent :deep(.v-skeleton-loader__image) {
  width: 100% !important;
  height: 100% !important;
  border-radius: inherit !important;
}
</style>

