<?php

namespace App\Http\Controllers;

use App\Models\CompanySetting;
use App\Services\DynamicMailService;
use App\Services\MoroccanTaxService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class CompanySettingController extends Controller
{
    use BroadcastsModelChanges;

    public function __construct(
        private ?MoroccanTaxService $taxService = null
    ) {
        $this->taxService ??= app(MoroccanTaxService::class);
    }

    /**
     * Return all company settings plus resolved Moroccan TVA fiscal context and city catalog.
     */
    public function index()
    {
        $settings = $this->buildEnrichedSettings();
        $fiscalContext = $settings['fiscal_context'];

        return response()->json([
            'settings' => $settings,
            'fiscal_context' => $fiscalContext,
            'moroccan_cities' => $this->taxService->getMoroccanCitiesCatalog(),
        ]);
    }

    /**
     * Bulk update company settings from form data.
     */
    public function update(Request $request)
    {
        $request->validate([
            'company_tva_regime' => 'nullable|string|in:auto,exempt_zero,standard_tva',
            'company_tva_rate' => 'nullable|numeric|min:0|max:100',
            'bank_agency' => 'nullable|string|max:120',
            'iban' => 'nullable|string|max:60',
            'support_contact_name' => 'nullable|string|max:120',
            'support_phone' => 'nullable|string|max:50',
            'support_whatsapp' => 'nullable|string|max:50',
            'support_email' => 'nullable|email|max:120',
        ]);

        $allowed = [
            'company_name', 'director_name', 'director_gender',
            'company_city', 'company_origin', 'company_address', 'adress',
            'company_tva_regime', 'company_tva_rate',
            'swift_code', 'phone_number', 'tel', 'fax_number', 'fax', 'email',
            'bank_name', 'name_bank', 'bank_agency', 'bank_account_number', 'num_compte', 'iban', 'capital',
            'ice', 'rc', 'cnss', 'tva_number', 'tva', 'itp', 'name',
            'support_contact_name', 'support_phone', 'support_whatsapp', 'support_email',
        ];

        $previousSettings = CompanySetting::getAllSettings();
        $data = $request->only($allowed);

        // Keep company_city and company_origin cleanly synchronized when either changes
        $oldCity = trim((string) ($previousSettings['company_city'] ?? ''));
        $oldOrigin = trim((string) ($previousSettings['company_origin'] ?? ''));

        if (array_key_exists('company_city', $data) && trim((string) $data['company_city']) !== '') {
            $newCity = trim((string) $data['company_city']);
            $incomingOrigin = array_key_exists('company_origin', $data) ? trim((string) $data['company_origin']) : '';
            if ($incomingOrigin === '' || ($newCity !== $oldCity && $incomingOrigin === $oldOrigin)) {
                $data['company_origin'] = $newCity;
            }
        } elseif (array_key_exists('company_origin', $data) && trim((string) $data['company_origin']) !== '') {
            $newOrigin = trim((string) $data['company_origin']);
            if ($newOrigin !== $oldOrigin || $oldCity === '') {
                $data['company_city'] = $newOrigin;
            }
        }

        // Normalize company_address <-> adress smoothly
        if (array_key_exists('company_address', $data)) {
            $data['adress'] = $data['company_address'];
        } elseif (array_key_exists('adress', $data)) {
            $data['company_address'] = $data['adress'];
        }

        foreach ($data as $key => $value) {
            if ($key === 'company_tva_rate' && ($value === '' || $value === null)) {
                CompanySetting::setValue($key, null);
                continue;
            }
            CompanySetting::setValue($key, $value === null ? null : (string) $value);
        }

        $allSettings = $this->buildEnrichedSettings();
        $fiscalContext = $allSettings['fiscal_context'];

        // Broadcast to other users (includes fiscal_context for real-time store sync)
        $this->broadcastChange('CompanySetting', 'updated', 0, $allSettings);

        return response()->json([
            'message' => 'Settings updated successfully',
            'settings' => $allSettings,
            'fiscal_context' => $fiscalContext,
            'moroccan_cities' => $this->taxService->getMoroccanCitiesCatalog(),
        ]);
    }

    /**
     * Resolve legacy aliases, logo URLs, and Moroccan TVA fiscal context on settings array.
     */
    private function buildEnrichedSettings(): array
    {
        $settings = CompanySetting::getAllSettings();

        if (empty($settings['company_address']) && !empty($settings['adress'])) {
            $settings['company_address'] = $settings['adress'];
        }
        if (empty($settings['phone_number']) && !empty($settings['tel'])) {
            $settings['phone_number'] = $settings['tel'];
        }
        if (empty($settings['fax_number']) && !empty($settings['fax'])) {
            $settings['fax_number'] = $settings['fax'];
        }
        if (empty($settings['bank_name']) && !empty($settings['name_bank'])) {
            $settings['bank_name'] = $settings['name_bank'];
        }
        if (empty($settings['bank_account_number']) && !empty($settings['num_compte'])) {
            $settings['bank_account_number'] = $settings['num_compte'];
        }
        $settings['bank_agency'] = $settings['bank_agency'] ?? '';
        $settings['iban'] = $settings['iban'] ?? '';
        if (empty($settings['rib']) && !empty($settings['bank_account_number'])) {
            $settings['rib'] = $settings['bank_account_number'];
        }
        if (empty($settings['tva_number']) && !empty($settings['tva'])) {
            $settings['tva_number'] = $settings['tva'];
        }

        $fiscalContext = $this->taxService->getCompanyFiscalContext($settings);
        if (empty($settings['company_city'])) {
            $settings['company_city'] = $fiscalContext['company_city'];
        }
        if (empty($settings['company_origin'])) {
            $settings['company_origin'] = $fiscalContext['company_city'];
        }
        if (empty($settings['company_tva_regime'])) {
            $settings['company_tva_regime'] = $fiscalContext['regime_mode'];
        }
        $settings['fiscal_context'] = $fiscalContext;

        if (!empty($settings['logo_invoice_path'])) {
            $settings['logo_invoice_url'] = asset('storage/' . $settings['logo_invoice_path']);
        }
        if (!empty($settings['logo_invoice_body_path'])) {
            $settings['logo_invoice_body_url'] = asset('storage/' . $settings['logo_invoice_body_path']);
        }
        if (!empty($settings['invoice_header_image_path'])) {
            $settings['invoice_header_image_url'] = asset('storage/' . $settings['invoice_header_image_path']);
        }

        // Public support contact defaults for Forgot Password & email templates
        $settings['support_contact_name'] = trim((string) ($settings['support_contact_name'] ?? '')) !== ''
            ? $settings['support_contact_name']
            : DynamicMailService::DEFAULT_SUPPORT_CONTACT_NAME;
        $settings['support_phone'] = trim((string) ($settings['support_phone'] ?? '')) !== ''
            ? $settings['support_phone']
            : DynamicMailService::DEFAULT_SUPPORT_PHONE;
        $settings['support_whatsapp'] = trim((string) ($settings['support_whatsapp'] ?? '')) !== ''
            ? $settings['support_whatsapp']
            : DynamicMailService::DEFAULT_SUPPORT_WHATSAPP;
        $settings['support_email'] = trim((string) ($settings['support_email'] ?? '')) !== ''
            ? $settings['support_email']
            : DynamicMailService::DEFAULT_SUPPORT_EMAIL;

        return $settings;
    }

    /**
     * Handle logo file uploads.
     */
    public function uploadLogo(Request $request)
    {
        $request->validate([
            'logo_type' => 'required|in:logo_invoice,logo_invoice_body,invoice_header_image',
            'logo'      => 'required|image|mimes:png,jpg,jpeg,svg,webp|max:4096',
        ]);

        $type = $request->logo_type;
        $key  = $type . '_path';

        // Delete old logo if exists
        $oldPath = CompanySetting::getValue($key);
        if ($oldPath && Storage::disk('public')->exists($oldPath)) {
            Storage::disk('public')->delete($oldPath);
        }

        // Store new logo
        $path = $request->file('logo')->store('images/company', 'public');

        // Automatically convert solid white/near-white background to transparent
        // so the logo matches the applied theme mode (dark or light) seamlessly
        $this->ensureTransparentBackground($path);

        CompanySetting::setValue($key, $path);

        // Broadcast updated settings to other users
        $allSettings = $this->buildEnrichedSettings();
        $this->broadcastChange('CompanySetting', 'updated', 0, $allSettings);

        return response()->json([
            'message' => 'Logo uploaded successfully',
            'path'    => $path,
            'url'     => asset('storage/' . $path),
        ]);
    }

    /**
     * Delete an uploaded logo or invoice header image.
     */
    public function deleteLogo($type)
    {
        if (!in_array($type, ['logo_invoice', 'logo_invoice_body', 'invoice_header_image'])) {
            return response()->json(['message' => 'Invalid logo type'], 422);
        }

        $key = $type . '_path';
        $oldPath = CompanySetting::getValue($key);
        if ($oldPath && Storage::disk('public')->exists($oldPath)) {
            Storage::disk('public')->delete($oldPath);
        }
        CompanySetting::setValue($key, null);

        $allSettings = $this->buildEnrichedSettings();
        $this->broadcastChange('CompanySetting', 'updated', 0, $allSettings);

        return response()->json([
            'message'  => 'Logo deleted successfully',
            'settings' => $allSettings,
            'fiscal_context' => $allSettings['fiscal_context'],
        ]);
    }

    /**
     * Public endpoint – returns logo URLs and safe public branding/support contact without authentication.
     * Used by login, forgot-password, and reset-password views.
     * NEVER exposes SMTP credentials or private banking/fiscal data.
     */
    public function publicLogos()
    {
        $logos = [];

        $invoicePath = CompanySetting::getValue('logo_invoice_path');
        if ($invoicePath) {
            $logos['logo_invoice_url'] = asset('storage/' . $invoicePath);
        }

        $bodyPath = CompanySetting::getValue('logo_invoice_body_path');
        if ($bodyPath) {
            $logos['logo_invoice_body_url'] = asset('storage/' . $bodyPath);
        }

        $headerPath = CompanySetting::getValue('invoice_header_image_path');
        if ($headerPath) {
            $logos['invoice_header_image_url'] = asset('storage/' . $headerPath);
        }

        $companyName = trim((string) (CompanySetting::getValue('company_name') ?: CompanySetting::getValue('name') ?: config('app.name', 'Jupiter')));
        $companyCity = trim((string) (CompanySetting::getValue('company_city') ?: CompanySetting::getValue('company_origin') ?: ''));
        $supportName = trim((string) (CompanySetting::getValue('support_contact_name') ?? ''));
        $supportPhone = trim((string) (CompanySetting::getValue('support_phone') ?? ''));
        $supportWhatsapp = trim((string) (CompanySetting::getValue('support_whatsapp') ?? ''));
        $supportEmail = trim((string) (CompanySetting::getValue('support_email') ?? ''));

        $logos['company_name'] = $companyName !== '' ? $companyName : 'Jupiter';
        $logos['company_city'] = $companyCity;
        $logos['support_contact_name'] = $supportName !== '' ? $supportName : DynamicMailService::DEFAULT_SUPPORT_CONTACT_NAME;
        $logos['support_phone'] = $supportPhone !== '' ? $supportPhone : DynamicMailService::DEFAULT_SUPPORT_PHONE;
        $logos['support_whatsapp'] = $supportWhatsapp !== '' ? $supportWhatsapp : DynamicMailService::DEFAULT_SUPPORT_WHATSAPP;
        $logos['support_email'] = $supportEmail !== '' ? $supportEmail : DynamicMailService::DEFAULT_SUPPORT_EMAIL;

        return response()->json($logos);
    }

    /**
     * Checks if an uploaded logo has a solid white/near-white background and makes it transparent.
     * This ensures the logo matches the application theme mode (dark or light) seamlessly.
     */
    protected function ensureTransparentBackground(string $relativePath): void
    {
        try {
            $fullPath = Storage::disk('public')->path($relativePath);
            if (!file_exists($fullPath)) {
                return;
            }

            $info = @getimagesize($fullPath);
            if (!$info) {
                return;
            }

            $mime = $info['mime'] ?? '';
            $src = null;

            if ($mime === 'image/png') {
                $src = @imagecreatefrompng($fullPath);
            } elseif ($mime === 'image/jpeg') {
                $src = @imagecreatefromjpeg($fullPath);
            } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
                $src = @imagecreatefromwebp($fullPath);
            }

            if (!$src) {
                return;
            }

            $w = imagesx($src);
            $h = imagesy($src);

            if ($w <= 0 || $h <= 0) {
                @imagedestroy($src);
                return;
            }

            // Check corner and perimeter samples
            $samples = [
                [0, 0], [$w - 1, 0], [0, $h - 1], [$w - 1, $h - 1],
                [(int)($w / 2), 0], [(int)($w / 2), $h - 1],
                [0, (int)($h / 2)], [$w - 1, (int)($h / 2)],
                [min(4, $w - 1), min(4, $h - 1)],
                [max(0, $w - 5), min(4, $h - 1)],
                [min(4, $w - 1), max(0, $h - 5)],
                [max(0, $w - 5), max(0, $h - 5)],
            ];

            $whiteCount = 0;
            foreach ($samples as $pt) {
                $rgba = imagecolorat($src, $pt[0], $pt[1]);
                $c = imagecolorsforindex($src, $rgba);
                // In GD, alpha 0 = fully opaque. Check for high RGB and opaque.
                if (($c['alpha'] ?? 0) === 0 && $c['red'] >= 235 && $c['green'] >= 235 && $c['blue'] >= 235) {
                    $whiteCount++;
                }
            }

            // If majority of sampled border points are white, transparentize
            if ($whiteCount >= 6) {
                $out = imagecreatetruecolor($w, $h);
                imagealphablending($out, false);
                imagesavealpha($out, true);

                for ($x = 0; $x < $w; $x++) {
                    for ($y = 0; $y < $h; $y++) {
                        $rgba = imagecolorat($src, $x, $y);
                        $c = imagecolorsforindex($src, $rgba);
                        $minC = min($c['red'], $c['green'], $c['blue']);

                        if ($minC >= 250) {
                            $col = imagecolorallocatealpha($out, 0, 0, 0, 127);
                        } elseif ($minC >= 220) {
                            $factor = ($minC - 220) / (250 - 220);
                            $alpha = (int)($factor * 127);
                            $col = imagecolorallocatealpha($out, $c['red'], $c['green'], $c['blue'], $alpha);
                        } else {
                            $col = imagecolorallocatealpha($out, $c['red'], $c['green'], $c['blue'], $c['alpha'] ?? 0);
                        }
                        imagesetpixel($out, $x, $y, $col);
                    }
                }

                imagepng($out, $fullPath);
                @imagedestroy($out);
            }

            @imagedestroy($src);
        } catch (\Throwable $e) {
            \Log::warning('Failed to transparentize logo background: ' . $e->getMessage());
        }
    }
}
