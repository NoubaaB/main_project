<?php

namespace App\Http\Controllers;

use App\Models\CompanySetting;
use App\Models\CustomChart;
use App\Models\PasswordResetLog;
use App\Models\StaticCharge;
use App\Models\User;
use App\Services\DynamicMailService;
use App\Traits\BroadcastsModelChanges;
use App\Models\WarehouseCategory;
use App\Models\Origin;
use App\Models\Fishery;
use App\Models\PackageType;
use App\Models\FishType;
use App\Models\FishProcessType;
use App\Models\ChargeCategory;
use App\Models\ShippingCategory;
use App\Models\Client;
use App\Models\FishFamily;
use App\Models\Formula;
use App\Models\GuanoType;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Models\PasswordReset;
use App\Models\Ship;
use App\Models\Supplier;
use App\Models\Truck;
use App\Models\Warehouse;
use App\Models\DetailChargeCategory;
use App\Models\DetailShippingCategory;
use App\Models\DetailProductionCategory;
use App\Models\DetailInventoryCategory;
use App\Models\WarehouseTransferCategory;
use App\Models\ProductionCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Routing\Controllers\HasMiddleware;

class AuthController extends Controller implements HasMiddleware
{
    use BroadcastsModelChanges;

    /**
     * Get the middleware that should be assigned to the controller.
     */
    public static function middleware(): array
    {
        return [
            new Middleware('auth:sanctum', except: ['register', 'login', 'forgotPassword', 'validateResetToken', 'resetPassword']),
        ];
    }


    public function register(Request $request): JsonResponse
    {
        //validate data
        $data = $request->validate([
            'name' => 'required|string|max:50',
            'email' => 'required|string|email|unique:users,email|max:100|min:6',
            'phone' => 'sometimes|string|max:25',
            'address' => 'sometimes|string|max:250',
            'password' => 'min:6|required_with:confirm_password|same:confirm_password|max:250',
            'role_id' => 'required|numeric|distinct|exists:roles,id'
        ]);


        //hash password
        $data['password'] = Hash::make($data['password']);

        //create user
        $user = User::create($data);

        //create token
        $token = $user->createToken($user->name)->plainTextToken;
        return response()->json([
            'user' => $user,
            'token' => $token,
            ...$this->getData()
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        //validate data
        $data = $request->validate([
            'email' => 'required|string|email',
            'password' => 'required|string'
        ]);

        $throttleKey = $this->loginThrottleKey($data['email'], (string) $request->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $retryAfter = max(1, RateLimiter::availableIn($throttleKey));
            return response()->json([
                'message' => "Too many login attempts. Please try again in {$retryAfter} seconds.",
                'retry_after' => $retryAfter,
                'rate_limited' => true,
            ], 429);
        }

        $user = User::where("email", $data['email'])->first();
        if (!$user || !Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($throttleKey, 60);
            return response()->json(['message' => "email or password not correct"], 401);
        }

        // Check if user account is disabled
        if (!$user->is_active) {
            return response()->json([
                'message' => 'account_disabled',
                'disabled' => true,
            ], 403);
        }

        RateLimiter::clear($throttleKey);

        //create token
        $token = $user->createToken($user->name)->plainTextToken;
        return response()->json([
            'user' => $user,
            'token' => $token,
            ...$this->getData()
        ], 201);
    }

    /**
     * Public password recovery request endpoint (rate-limited, spam-guarded, daily-limit-enforced).
     */
    public function forgotPassword(Request $request, DynamicMailService $mailService): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|string|email|max:150',
            'locale' => 'nullable|string|in:en,fr,es',
        ]);

        $normalizedEmail = strtolower(trim($data['email']));
        $throttleKey = 'forgot-password:' . $normalizedEmail . '|' . (string) $request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $retryAfter = max(1, RateLimiter::availableIn($throttleKey));
            return response()->json([
                'success' => false,
                'mail_sent' => false,
                'mail_error' => null,
                'retry_after' => $retryAfter,
                'message' => "Too many recovery requests. Please try again in {$retryAfter} seconds.",
            ], 429);
        }

        RateLimiter::hit($throttleKey, 60);

        $support = $mailService->getSupportContact();
        $user = User::where('email', $data['email'])->first();
        if (!$user || !$user->is_active) {
            return response()->json([
                'success' => true,
                'mail_sent' => true,
                'mail_error' => null,
                'support' => $support,
                'message' => 'If an active account exists for this email address, a password recovery link has been sent.',
            ], 200);
        }

        $locale = $mailService->normalizeLocale($data['locale'] ?? 'en');

        if (!$user->can_recover_password) {
            $log = $mailService->recordBlockedResetLog(
                user: $user,
                channel: 'self_request',
                initiator: null,
                errorMessage: 'Password recovery is disabled for this account by an administrator.',
                locale: $locale,
                ipAddress: $request->ip(),
            );
            $this->broadcastChange('PasswordResetLog', 'created', (int) $log->id, $log->toBroadcastArray());

            return response()->json([
                'success' => false,
                'mail_sent' => false,
                'recovery_disabled' => true,
                'mail_error' => 'recovery_disabled',
                'message' => 'Password recovery is disabled for your account. Please contact technical support for assistance.',
                'support' => $support,
            ], 403);
        }

        $usage = $mailService->getDailyRecoveryUsage($user);
        if ($usage['limit_reached']) {
            $errorMsg = "Daily recovery mail limit reached ({$usage['sent_today']}/{$usage['limit']}).";
            $log = $mailService->recordBlockedResetLog(
                user: $user,
                channel: 'self_request',
                initiator: null,
                errorMessage: $errorMsg,
                locale: $locale,
                ipAddress: $request->ip(),
            );
            $this->broadcastChange('PasswordResetLog', 'created', (int) $log->id, $log->toBroadcastArray());

            return response()->json([
                'success' => false,
                'mail_sent' => false,
                'daily_limit_reached' => true,
                'mail_error' => 'daily_limit_reached',
                'daily_limit' => $usage['limit'],
                'sent_today' => $usage['sent_today'],
                'remaining_today' => $usage['remaining_today'],
                'message' => "Daily password recovery limit reached ({$usage['sent_today']}/{$usage['limit']}). Please try again tomorrow or contact technical support.",
                'support' => $support,
            ], 429);
        }

        $result = $mailService->issueAndSendPasswordReset(
            user: $user,
            channel: 'self_request',
            initiator: null,
            locale: $locale,
            ipAddress: $request->ip(),
        );

        if (!empty($result['log'])) {
            $this->broadcastChange('PasswordResetLog', 'created', (int) $result['log']->id, $result['log']->toBroadcastArray());
        }

        $mailError = null;
        if (!$result['sent']) {
            $mailError = !empty($result['recovery_inactive'])
                ? 'recovery_inactive'
                : 'mail_delivery_unavailable';
        }

        return response()->json([
            'success' => true,
            'mail_sent' => (bool) $result['sent'],
            'mail_error' => $mailError,
            'daily_limit' => $usage['limit'],
            'sent_today' => $result['sent'] ? ($usage['sent_today'] + 1) : $usage['sent_today'],
            'support' => $support,
            'message' => $result['sent']
                ? 'A password recovery link has been sent to your email address.'
                : 'We could not deliver the recovery email right now. Please contact technical support for immediate assistance.',
        ], 200);
    }

    /**
     * Public reset token validation endpoint for the ResetPassword page.
     */
    public function validateResetToken(Request $request, DynamicMailService $mailService): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|string|email',
            'token' => 'required|string',
        ]);

        $record = DB::table('password_reset_tokens')->where('email', $data['email'])->first();
        if (!$record || !Hash::check($data['token'], (string) $record->token)) {
            return response()->json([
                'valid' => false,
                'reason' => 'invalid',
                'user_name' => null,
                'expires_in_minutes' => null,
            ], 200);
        }

        $user = User::where('email', $data['email'])->first();
        if (!$user || !$user->is_active) {
            return response()->json([
                'valid' => false,
                'reason' => 'invalid',
                'user_name' => null,
                'expires_in_minutes' => null,
            ], 200);
        }

        if (!$user->can_recover_password) {
            return response()->json([
                'valid' => false,
                'reason' => 'recovery_disabled',
                'user_name' => null,
                'expires_in_minutes' => null,
                'support' => $mailService->getSupportContact(),
            ], 200);
        }

        $expireMinutes = $mailService->getResetExpireMinutes();
        $createdAt = $record->created_at ? Carbon::parse($record->created_at) : null;
        $expiresAt = $createdAt?->copy()->addMinutes($expireMinutes);

        if (!$expiresAt || $expiresAt->isPast()) {
            return response()->json([
                'valid' => false,
                'reason' => 'expired',
                'user_name' => null,
                'expires_in_minutes' => 0,
            ], 200);
        }

        $remainingMinutes = max(1, (int) ceil(now()->diffInSeconds($expiresAt, false) / 60));

        return response()->json([
            'valid' => true,
            'reason' => null,
            'user_name' => $user->name,
            'expires_in_minutes' => $remainingMinutes,
        ], 200);
    }

    /**
     * Public password reset completion endpoint: updates password, revokes all Sanctum tokens,
     * consumes single-use token, and marks latest PasswordResetLog as used.
     */
    public function resetPassword(Request $request, DynamicMailService $mailService): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|string|email',
            'token' => 'required|string',
            'password' => 'required|string|min:8|max:250|confirmed',
            'password_confirmation' => 'required|string',
        ]);

        $record = DB::table('password_reset_tokens')->where('email', $data['email'])->first();
        if (!$record || !Hash::check($data['token'], (string) $record->token)) {
            return response()->json([
                'success' => false,
                'reason' => 'invalid',
                'message' => 'This password reset link is invalid or has already been used.',
                'errors' => ['token' => ['This password reset link is invalid or has already been used.']],
            ], 422);
        }

        $user = User::where('email', $data['email'])->first();
        if (!$user || !$user->is_active) {
            return response()->json([
                'success' => false,
                'reason' => 'invalid',
                'message' => 'Account is unavailable for password reset.',
                'errors' => ['email' => ['Account is unavailable for password reset.']],
            ], 422);
        }

        if (!$user->can_recover_password) {
            return response()->json([
                'success' => false,
                'recovery_disabled' => true,
                'reason' => 'recovery_disabled',
                'message' => 'Password recovery is disabled for your account. Please contact technical support.',
                'support' => $mailService->getSupportContact(),
            ], 403);
        }

        $expireMinutes = $mailService->getResetExpireMinutes();
        $createdAt = $record->created_at ? Carbon::parse($record->created_at) : null;
        $expiresAt = $createdAt?->copy()->addMinutes($expireMinutes);

        if (!$expiresAt || $expiresAt->isPast()) {
            DB::table('password_reset_tokens')->where('email', $data['email'])->delete();

            return response()->json([
                'success' => false,
                'reason' => 'expired',
                'message' => 'This password reset link has expired. Please request a new recovery link.',
                'errors' => ['token' => ['This password reset link has expired.']],
            ], 422);
        }

        // Update password, rotate remember_token, and revoke ALL existing Sanctum tokens across devices
        $user->forceFill([
            'password' => Hash::make($data['password']),
            'remember_token' => Str::random(60),
        ])->save();
        $user->tokens()->delete();

        // Single-use token cleanup
        DB::table('password_reset_tokens')->where('email', $user->email)->delete();

        // Clear any login rate limiter lock for this user & IP
        RateLimiter::clear($this->loginThrottleKey($user->email, (string) $request->ip()));

        // Mark latest sent reset log as used
        $latestLog = PasswordResetLog::where('email', $user->email)
            ->where('status', PasswordResetLog::STATUS_SENT)
            ->whereNull('used_at')
            ->latest('id')
            ->first();

        if ($latestLog) {
            $latestLog->update(['used_at' => now()]);
            $latestLog->load(['user:id,name,email', 'initiator:id,name,email']);
            $this->broadcastChange('PasswordResetLog', 'updated', (int) $latestLog->id, $latestLog->toBroadcastArray());
        }

        return response()->json([
            'success' => true,
            'message' => 'Your password has been updated successfully. You can now sign in with your new password.',
        ], 200);
    }

    private function loginThrottleKey(string $email, string $ip): string
    {
        return 'login:' . strtolower(trim($email)) . '|' . $ip;
    }

    public function logout(): JsonResponse
    {
        //delete all tokens

        /** @var User $auth_user */
        $auth_user = Auth::user();

        $status = $auth_user->tokens()->delete();

        return response()->json(["status" => $status], 200);
    }

    public function me(): JsonResponse
    {
        $user = Auth::user();
        // $this->authorize("view", $user);

        return response()->json([
            "user" => $user,
            ...$this->getData()
        ], 200);
    }

    public function update(Request $request): JsonResponse
    {
        /** @var User $auth_user */
        $auth_user = Auth::user();

        $rules = [
            'name' => 'required|string|max:50',
            'email' => "required|email|max:100|unique:users,email,{$auth_user->id},id",
        ];

        // Password is optional – only validate if provided
        if ($request->filled('password')) {
            $rules['password'] = 'string|min:6|max:250|confirmed';
        }

        $data = $request->validate($rules);

        // Only hash password if it was provided
        if (isset($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        }

        $auth_user->update($data);
        $auth_user->load('role');

        return response()->json(['user' => $auth_user], 200);
    }

    public function forget(Request $request): JsonResponse
    {
        //validate data
        $data = $request->validate([
            'email' => 'required|email|exists:users,email'
        ]);

        //find user by email
        $user = User::where('email', $data['email'])->first();
        if (!isset($user->id)) {
            return response()->json(['error' => "user with that email is not found"], 401);
        }

        //create token
        $token = Str::random(32);

        //create reset_password
        $passwordReset = PasswordReset::create([
            "email" => $user->email,
            "token" => $token,
        ]);

        //send email to user email
        // Mail::to($user)->send(new ResetPasswordMail($token));

        return response()->json(["status" => true], 200);
    }

    public function reset(Request $request)
    {
        //validate data
        $data = $request->validate([
            'token' => 'required|string|exists:password_resets,token',
            'email' => 'required|string|email|exists:password_resets,email',
            'password' => 'min:6|required_with:confirm_password|same:confirm_password|max:250',
        ]);

        //find password_reset by token
        $passwordReset = PasswordReset::where("token", $data["token"])->first();
        if (!isset($passwordReset->email)) {
            return response()->json(['error' => "Invalid token"], 401);
        }

        //find user by email
        $user = User::where('email', $passwordReset->email)->first();

        //hash password
        $password = Hash::make($data["password"]);

        //update user password
        $status = $user->update(['password' => $password]);

        //delete all token that associated with this email
        PasswordReset::where('email', $passwordReset->email)->delete();

        // dd($user, $password);
        return response()->json(['message' => $status], 200);
    }

    function getData(): array
    {
        $loader = function (): array {
            $suppliers = Supplier::with(['warehouses:id,name,client_id,supplier_id,stock_type,has_sejour,warehouse_category_id,warehouse_type'])->get();
            $ships = Ship::all();
            $fish_types = FishType::all();
            $fish_type_prices = \Illuminate\Support\Facades\Schema::hasTable('fish_type_prices')
                ? \App\Models\FishTypePrice::query()
                    ->orderBy('date_start', 'desc')
                    ->orderBy('id', 'desc')
                    ->get()
                : collect();
            $fish_families = FishFamily::all();
            $package_types = PackageType::all();
            $package_type_prices = \Illuminate\Support\Facades\Schema::hasTable('package_type_prices')
                ? \App\Models\PackageTypePrice::query()
                    ->orderBy('date_start', 'desc')
                    ->orderBy('id', 'desc')
                    ->get()
                : collect();
            $guano_types = GuanoType::all();
            $guano_type_prices = \Illuminate\Support\Facades\Schema::hasTable('guano_type_prices')
                ? \App\Models\GuanoTypePrice::query()
                    ->orderBy('date_start', 'desc')
                    ->orderBy('id', 'desc')
                    ->get()
                : collect();
            $warehouses = Warehouse::with(['category', 'client:id,name', 'supplier:id,name', 'sejourRates'])->get();
            $warehouse_categories = WarehouseCategory::all();
            $fisheries = Fishery::all();
            $origins = Origin::all();
            $charge_categories = ChargeCategory::withCount('charges')->get();
            $shipping_categories = ShippingCategory::withCount('shippings')->get();
            $production_categories = ProductionCategory::withCount('productions')->get();
            $detail_charge_categories = DetailChargeCategory::all();
            $detail_shipping_categories = DetailShippingCategory::all();
            $detail_production_categories = DetailProductionCategory::all();
            $detail_inventory_categories = DetailInventoryCategory::all();
            $warehouse_transfer_categories = WarehouseTransferCategory::all();
            $clients = Client::with(['warehouses:id,name,client_id,supplier_id,stock_type,has_sejour,warehouse_category_id,warehouse_type'])->get();
            $formulas = Formula::all();
            $trucks = Truck::all();
            $fish_process_types = FishProcessType::all();
            $roles = \App\Models\Role::withCount('users')->get();
            $quality_parameters = \Illuminate\Support\Facades\Schema::hasTable('quality_parameters')
                ? \App\Models\QualityParameter::query()->ordered()->get()
                : collect();
            $quality_templates = \Illuminate\Support\Facades\Schema::hasTable('quality_templates')
                ? \App\Models\QualityTemplate::query()->ordered()->get()
                : collect();
            $quality_settings = \Illuminate\Support\Facades\Schema::hasTable('quality_settings')
                ? \App\Models\QualitySetting::current()
                : null;

            return [
                "suppliers" => $suppliers,
                "ships" => $ships,
                "fish_types" => $fish_types,
                "fish_type_prices" => $fish_type_prices,
                "fish_families" => $fish_families,
                "fish_process_types" => $fish_process_types,
                "package_types" => $package_types,
                "package_type_prices" => $package_type_prices,
                "guano_types" => $guano_types,
                "guano_type_prices" => $guano_type_prices,
                "warehouses" => $warehouses,
                "warehouse_categories" => $warehouse_categories,
                "charge_categories" => $charge_categories,
                "shipping_categories" => $shipping_categories,
                "clients" => $clients,
                "fisheries" => $fisheries,
                "origins" => $origins,
                "formulas" => $formulas,
                "trucks" => $trucks,
                "production_categories" => $production_categories,
                "detail_charge_categories" => $detail_charge_categories,
                "detail_shipping_categories" => $detail_shipping_categories,
                "detail_production_categories" => $detail_production_categories,
                "detail_inventory_categories" => $detail_inventory_categories,
                "warehouse_transfer_categories" => $warehouse_transfer_categories,
                "roles" => $roles,
                "quality_parameters" => $quality_parameters,
                "quality_templates" => $quality_templates,
                "quality_settings" => $quality_settings,
                "custom_charts" => CustomChart::with('series')->where('is_active', true)->orderBy('display_order')->get(),
                "static_charges" => StaticCharge::orderBy('created_at', 'desc')->get(),
            ];
        };

        $data = $this->rememberBootstrapLists($loader);

        // Always resolve live company settings & Moroccan TVA fiscal context on top of cached bootstrap lists
        // so fiscal city switches propagate immediately even across isolated cache contexts.
        $company_settings = CompanySetting::getAllSettings();
        if (empty($company_settings['company_address']) && !empty($company_settings['adress'])) {
            $company_settings['company_address'] = $company_settings['adress'];
        }
        if (empty($company_settings['bank_name']) && !empty($company_settings['name_bank'])) {
            $company_settings['bank_name'] = $company_settings['name_bank'];
        }
        if (empty($company_settings['bank_account_number']) && !empty($company_settings['num_compte'])) {
            $company_settings['bank_account_number'] = $company_settings['num_compte'];
        }
        $company_settings['bank_agency'] = $company_settings['bank_agency'] ?? '';
        $company_settings['iban'] = $company_settings['iban'] ?? '';
        if (empty($company_settings['rib']) && !empty($company_settings['bank_account_number'])) {
            $company_settings['rib'] = $company_settings['bank_account_number'];
        }
        $taxService = app(\App\Services\MoroccanTaxService::class);
        $fiscalContext = $taxService->getCompanyFiscalContext($company_settings);
        if (empty($company_settings['company_city'])) {
            $company_settings['company_city'] = $fiscalContext['company_city'];
        }
        if (empty($company_settings['company_origin'])) {
            $company_settings['company_origin'] = $fiscalContext['company_city'];
        }
        if (empty($company_settings['company_tva_regime'])) {
            $company_settings['company_tva_regime'] = $fiscalContext['regime_mode'];
        }
        $company_settings['fiscal_context'] = $fiscalContext;

        if (!empty($company_settings['logo_invoice_path'])) {
            $company_settings['logo_invoice_url'] = asset('storage/' . $company_settings['logo_invoice_path']);
        }
        if (!empty($company_settings['logo_invoice_body_path'])) {
            $company_settings['logo_invoice_body_url'] = asset('storage/' . $company_settings['logo_invoice_body_path']);
        }
        if (!empty($company_settings['invoice_header_image_path'])) {
            $company_settings['invoice_header_image_url'] = asset('storage/' . $company_settings['invoice_header_image_path']);
        }

        $company_settings['support_contact_name'] = trim((string) ($company_settings['support_contact_name'] ?? '')) !== ''
            ? $company_settings['support_contact_name']
            : DynamicMailService::DEFAULT_SUPPORT_CONTACT_NAME;
        $company_settings['support_phone'] = trim((string) ($company_settings['support_phone'] ?? '')) !== ''
            ? $company_settings['support_phone']
            : DynamicMailService::DEFAULT_SUPPORT_PHONE;
        $company_settings['support_whatsapp'] = trim((string) ($company_settings['support_whatsapp'] ?? '')) !== ''
            ? $company_settings['support_whatsapp']
            : DynamicMailService::DEFAULT_SUPPORT_WHATSAPP;
        $company_settings['support_email'] = trim((string) ($company_settings['support_email'] ?? '')) !== ''
            ? $company_settings['support_email']
            : DynamicMailService::DEFAULT_SUPPORT_EMAIL;

        $data["company_settings"] = $company_settings;
        $data["fiscal_context"] = $fiscalContext;
        $data["moroccan_cities"] = $taxService->getMoroccanCitiesCatalog();

        return $data;
    }

    /**
     * Cache bootstrap catalog lists in the file store (outside MySQL max_allowed_packet limits),
     * falling back gracefully to direct DB loading if file caching fails.
     */
    private function rememberBootstrapLists(callable $loader): array
    {
        if (config('cache.default') === 'array') {
            return \Illuminate\Support\Facades\Cache::remember('auth_bootstrap_data', 3600, $loader);
        }

        try {
            $fileCache = \Illuminate\Support\Facades\Cache::store('file');
            $cached = $fileCache->get('auth_bootstrap_data');
            if (is_array($cached) && array_key_exists('suppliers', $cached)) {
                return $cached;
            }

            $fresh = $loader();
            try {
                $fileCache->put('auth_bootstrap_data', $fresh, 3600);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('[AuthController] File cache write skipped: ' . $e->getMessage());
            }

            return $fresh;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[AuthController] Bootstrap cache fallback: ' . $e->getMessage());
            return $loader();
        }
    }
}
