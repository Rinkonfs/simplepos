<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Hash, Mail, RateLimiter, Schema};

class AuthController extends Controller
{
    private function applySmtpSettings(): array
    {
        $s = Setting::pluck('value', 'key')->toArray();
        if (!empty($s['mail_host'])) {
            config([
                'mail.default' => 'smtp',
                'mail.mailers.smtp.host' => $s['mail_host'],
                'mail.mailers.smtp.port' => (int) ($s['mail_port'] ?? 587),
                'mail.mailers.smtp.username' => $s['mail_username'] ?? null,
                'mail.mailers.smtp.password' => $s['mail_password'] ?? null,
                'mail.mailers.smtp.encryption' => ($s['mail_encryption'] ?? 'tls') === 'none' ? null : ($s['mail_encryption'] ?? 'tls'),
                'mail.from.address' => $s['mail_from_address'] ?: 'hello@example.com',
                'mail.from.name' => $s['mail_from_name'] ?: 'StockPro POS',
            ]);
        }
        return $s;
    }

    private function sendVerificationCode(string $email): ?string
    {
        $code = (string) random_int(100000, 999999);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => 'verify:' . $email],
            ['token' => Hash::make($code), 'created_at' => now()]
        );

        $s = $this->applySmtpSettings();

        try {
            Mail::raw("Your StockPro POS email verification code is: {$code} (valid for 30 minutes)", function ($m) use ($email) {
                $m->to($email)->subject('Verify Your Email Address');
            });
            return null;
        } catch (\Throwable $e) {
            if (!empty($s['mail_host'])) {
                throw $e;
            }
            return $code; // Local fallback when SMTP is not configured
        }
    }

    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $email = strtolower(trim($request->email));
        $key = 'login:' . $email . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);
            return response()->json([
                'message' => "Too many failed login attempts. Try again in {$seconds} seconds.",
            ], 429);
        }

        $user = User::where('email', $email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            RateLimiter::hit($key, 300);
            $remaining = RateLimiter::remaining($key, 5);
            return response()->json([
                'message' => "Invalid credentials. {$remaining} attempt(s) remaining.",
            ], 401);
        }

        if (!$user->email_verified_at) {
            return response()->json([
                'message' => 'Please verify your email before logging in.',
                'requires_verification' => true,
                'email' => $user->email,
            ], 403);
        }

        RateLimiter::clear($key);

        return response()->json([
            'token' => $user->createToken('pos-token')->plainTextToken,
            'user' => $user,
        ]);
    }

    public function register(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'phone' => 'nullable|string|max:30',
            'password' => 'required|string|min:6',
            'locale' => 'nullable|in:en,id,bn',
        ]);

        $email = strtolower(trim($data['email']));

        $user = User::create([
            'name' => strtolower(trim($data['name'])),
            'email' => $email,
            'phone' => $data['phone'] ?? null,
            'password' => Hash::make($data['password']),
            'role' => 'customer',
            'locale' => $data['locale'] ?? 'en',
            'email_verified_at' => null,
        ]);

        try {
            $localCode = $this->sendVerificationCode($email);
        } catch (\Throwable $e) {
            return response()->json([
                'requires_verification' => true,
                'email' => $email,
                'message' => 'Account created, but email failed to send: ' . $e->getMessage(),
            ], 201);
        }

        return response()->json([
            'requires_verification' => true,
            'email' => $email,
            'message' => $localCode
                ? "SMTP not configured. Local verification code: {$localCode}"
                : 'Account created! Please check your email for the 6-digit verification code.',
        ], 201);
    }

    public function verifyEmail(Request $request)
    {
        $request->validate([
            'email' => 'required|email|exists:users,email',
            'code' => 'required|string',
        ]);

        $email = strtolower(trim($request->email));
        $key = 'verify:' . $email . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);
            return response()->json(['message' => "Too many attempts. Try again in {$seconds}s."], 429);
        }

        $record = DB::table('password_reset_tokens')->where('email', 'verify:' . $email)->first();
        $expired = !$record || Carbon::parse($record->created_at)->addMinutes(30)->isPast();

        if ($expired || !Hash::check(trim($request->code), $record->token)) {
            RateLimiter::hit($key, 300);
            return response()->json(['message' => 'Invalid or expired verification code'], 422);
        }

        RateLimiter::clear($key);
        $user = User::where('email', $email)->firstOrFail();
        $user->forceFill(['email_verified_at' => now()])->save();
        DB::table('password_reset_tokens')->where('email', 'verify:' . $email)->delete();

        return response()->json([
            'token' => $user->createToken('pos-token')->plainTextToken,
            'user' => $user->fresh(),
        ]);
    }

    public function resendVerification(Request $request)
    {
        $request->validate(['email' => 'required|email|exists:users,email']);
        $email = strtolower(trim($request->email));

        $user = User::where('email', $email)->firstOrFail();
        if ($user->email_verified_at) {
            return response()->json(['message' => 'Email is already verified. You can sign in.']);
        }

        try {
            $localCode = $this->sendVerificationCode($email);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'SMTP Error: ' . $e->getMessage()], 500);
        }

        return response()->json([
            'message' => $localCode
                ? "SMTP not configured. Local verification code: {$localCode}"
                : 'A new verification code has been sent to your email!',
        ]);
    }

    public function forgotPassword(Request $request)
    {
        $request->validate(['email' => 'required|email|exists:users,email']);
        $email = strtolower(trim($request->email));
        $code = (string) random_int(100000, 999999);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            ['token' => Hash::make($code), 'created_at' => now()]
        );

        $s = $this->applySmtpSettings();

        try {
            Mail::raw("Your StockPro POS password reset code is: {$code} (valid for 15 minutes)", function ($m) use ($email) {
                $m->to($email)->subject('Password Reset Code');
            });
        } catch (\Throwable $e) {
            if (!empty($s['mail_host'])) {
                return response()->json(['message' => 'SMTP Error: ' . $e->getMessage()], 500);
            }
            return response()->json(['message' => "SMTP not configured. Local reset code: {$code}"]);
        }

        return response()->json(['message' => 'Reset code sent to your email!']);
    }

    public function resetPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email|exists:users,email',
            'code' => 'required|string',
            'password' => 'required|string|min:6|confirmed',
        ]);

        $email = strtolower(trim($request->email));
        $key = 'reset:' . $email . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);
            return response()->json(['message' => "Too many attempts. Try again in {$seconds}s."], 429);
        }

        $record = DB::table('password_reset_tokens')->where('email', $email)->first();
        $expired = !$record || Carbon::parse($record->created_at)->addMinutes(15)->isPast();

        if ($expired || !Hash::check($request->code, $record->token)) {
            RateLimiter::hit($key, 300);
            return response()->json(['message' => 'Invalid or expired reset code'], 422);
        }

        RateLimiter::clear($key);
        User::where('email', $email)->update(['password' => Hash::make($request->password)]);
        DB::table('password_reset_tokens')->where('email', $email)->delete();

        return response()->json(['message' => 'Password reset successfully! You can now sign in.']);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'Logged out']);
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:30',
            'saved_address' => 'nullable|string|max:500',
            'grade_class' => 'nullable|string|max:50',
            'student_id' => 'nullable|string|max:50',
            'card_number' => 'nullable|string|max:50',
            'password' => 'nullable|string|min:6|confirmed',
            'photo' => 'nullable|image|max:10240',
        ]);

        $data['name'] = strtolower(trim($data['name']));

        if ($request->hasFile('photo')) {
            $path = $request->file('photo')->store('users', 'public');
            $data['photo_url'] = asset('storage/' . $path);
        }

        if (!empty($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        } else {
            unset($data['password']);
        }

        $user->update($data);
        return response()->json($user->fresh());
    }

    public function saveAddress(Request $request)
    {
        $data = $request->validate(['saved_address' => 'required|string|max:500']);
        $request->user()->update($data);
        return response()->json($request->user());
    }

    public function customers(Request $request)
    {
        $isShop = $request->user()->role === 'shop';
        $q = trim((string) $request->get('q', ''));

        $query = User::where('role', 'customer');

        if ($q !== '') {
            $query->where(function ($sub) use ($q) {
                $sub->where('name', 'like', "%{$q}%")
                    ->orWhere('student_id', 'like', "%{$q}%")
                    ->orWhere('card_number', 'like', "%{$q}%")
                    ->orWhere('grade_class', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%");
            });
        }

        $columns = $isShop
            ? ['id', 'name', 'grade_class']
            : ['id', 'name', 'email', 'phone', 'saved_address', 'grade_class', 'student_id', 'card_number'];

        return response()->json($query->select($columns)->orderBy('name')->get());
    }

    public function users()
    {
        return response()->json(
            User::select('id', 'name', 'email', 'phone', 'role', 'saved_address', 'grade_class', 'student_id', 'card_number', 'photo_url', 'locale')
                ->orderBy('name')
                ->get()
        );
    }

    public function storeUser(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'phone' => 'nullable|string|max:30',
            'saved_address' => 'nullable|string|max:500',
            'grade_class' => 'nullable|string|max:50',
            'student_id' => 'nullable|string|max:50',
            'card_number' => 'nullable|string|max:50',
            'password' => 'required|string|min:6',
            'role' => 'required|in:super_admin,seller,customer,shop',
            'photo' => 'nullable|image|max:10240',
        ]);

        $data['name'] = strtolower(trim($data['name']));
        $data['email'] = strtolower(trim($data['email']));

        if ($request->hasFile('photo')) {
            $path = $request->file('photo')->store('users', 'public');
            $data['photo_url'] = asset('storage/' . $path);
        }

        $data['password'] = Hash::make($data['password']);
        $user = User::create($data);
        $user->forceFill(['email_verified_at' => now()])->save();

        return response()->json($user, 201);
    }

    public function updateUser(Request $request, User $user)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email,' . $user->id,
            'phone' => 'nullable|string|max:30',
            'saved_address' => 'nullable|string|max:500',
            'grade_class' => 'nullable|string|max:50',
            'student_id' => 'nullable|string|max:50',
            'card_number' => 'nullable|string|max:50',
            'role' => 'required|in:super_admin,seller,customer,shop',
            'password' => 'nullable|string|min:6',
            'photo' => 'nullable|image|max:10240',
        ]);

        $data['name'] = strtolower(trim($data['name']));
        $data['email'] = strtolower(trim($data['email']));

        if ($request->hasFile('photo')) {
            $path = $request->file('photo')->store('users', 'public');
            $data['photo_url'] = asset('storage/' . $path);
        }

        if (!empty($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        } else {
            unset($data['password']);
        }

        $user->update($data);
        return response()->json($user);
    }

    public function bulkImportUsers(Request $request)
    {
        $request->validate(['file' => 'required|mimes:csv,txt']);
        $path = $request->file('file')->getRealPath();
        $firstLine = fgets(fopen($path, 'r'));
        $delimiter = (substr_count($firstLine, ';') > substr_count($firstLine, ',')) ? ';' : ',';

        $handle = fopen($path, 'r');
        try {
            $rawHeader = fgetcsv($handle, 0, $delimiter);
            if (!$rawHeader) {
                return response()->json(['message' => 'CSV file is empty'], 422);
            }

            $header = array_map(function ($h) {
                $h = preg_replace('/^\xEF\xBB\xBF/', '', $h);
                return str_replace(' ', '_', strtolower(trim($h)));
            }, $rawHeader);

            $count = 0;
            while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                if (count($row) === 1 && trim((string) $row[0]) === '') continue;
                $row = array_pad(array_slice($row, 0, count($header)), count($header), '');
                $data = array_combine($header, $row);

                $email = strtolower(trim($data['email'] ?? ''));
                if ($email === '') continue;

                $role = strtolower(trim($data['role'] ?? 'customer'));
                if (!in_array($role, ['super_admin', 'seller', 'customer', 'shop'])) {
                    $role = 'customer';
                }

                $existing = User::where('email', $email)->first();
                $payload = [
                    'name' => strtolower(trim($data['name'] ?? ($existing?->name ?? 'user'))),
                    'phone' => trim($data['phone'] ?? '') ?: $existing?->phone,
                    'role' => $role,
                    'saved_address' => trim($data['saved_address'] ?? '') ?: $existing?->saved_address,
                    'grade_class' => trim($data['grade_class'] ?? '') ?: $existing?->grade_class,
                    'student_id' => trim($data['student_id'] ?? '') ?: $existing?->student_id,
                    'card_number' => trim($data['card_number'] ?? '') ?: $existing?->card_number,
                ];

                if (!empty(trim($data['password'] ?? ''))) {
                    $payload['password'] = Hash::make(trim($data['password']));
                } elseif (!$existing) {
                    $payload['password'] = Hash::make('password');
                }

                $u = User::updateOrCreate(['email' => $email], $payload);
                if (!$u->email_verified_at) {
                    $u->forceFill(['email_verified_at' => now()])->save();
                }
                $count++;
            }
        } finally {
            fclose($handle);
        }

        return response()->json(['message' => "Imported/updated {$count} users successfully!"]);
    }

    public function destroyUser(User $user)
    {
        if ($user->id === auth()->id()) {
            return response()->json(['message' => 'Cannot delete yourself'], 422);
        }
        $user->delete();
        return response()->json(['message' => 'User deleted']);
    }

    public function destroyAllUsers(Request $request)
    {
        Schema::disableForeignKeyConstraints();
        User::where('id', '!=', $request->user()->id)->delete();
        Schema::enableForeignKeyConstraints();

        return response()->json(['message' => 'All other users deleted (your current Super Admin account was kept).']);
    }
}