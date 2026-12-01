<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    public function index()
    {
        $s = Setting::pluck('value', 'key');

        return response()->json([
            'currency_symbol' => $s['currency_symbol'] ?? '$',
            'currency_code' => $s['currency_code'] ?? 'USD',
            'tax_rate' => (float) ($s['tax_rate'] ?? 0),
            'enable_grade_class' => ($s['enable_grade_class'] ?? '0') === '1',
            'enable_student_id' => ($s['enable_student_id'] ?? '0') === '1',
            'enable_card_number' => ($s['enable_card_number'] ?? '0') === '1',

            // Payment Methods & Details
            'enable_cash' => ($s['enable_cash'] ?? '1') === '1',
            'cash_details' => $s['cash_details'] ?? '',
            'enable_card' => ($s['enable_card'] ?? '1') === '1',
            'card_details' => $s['card_details'] ?? '',
            'enable_mobile_wallet' => ($s['enable_mobile_wallet'] ?? '1') === '1',
            'mobile_wallet_details' => $s['mobile_wallet_details'] ?? '',

            // Delivery & Pickup Options
            'enable_pickup' => ($s['enable_pickup'] ?? '1') === '1',
            'enable_delivery' => ($s['enable_delivery'] ?? '1') === '1',
            'delivery_options' => json_decode($s['delivery_options'] ?? '[]', true) ?: [
                ['name' => 'Standard Delivery', 'fee' => 0],
            ],
        ]);
    }

    public function adminIndex()
    {
        $public = $this->index()->getData(true);
        $s = Setting::pluck('value', 'key');

        return response()->json(array_merge($public, [
            'mail_host' => $s['mail_host'] ?? '',
            'mail_port' => $s['mail_port'] ?? '587',
            'mail_username' => $s['mail_username'] ?? '',
            'mail_password' => $s['mail_password'] ?? '',
            'mail_encryption' => $s['mail_encryption'] ?? 'tls',
            'mail_from_address' => $s['mail_from_address'] ?? '',
            'mail_from_name' => $s['mail_from_name'] ?? 'StockPro POS',

            'sms_enabled' => ($s['sms_enabled'] ?? '0') === '1',
            'sms_provider' => $s['sms_provider'] ?? 'custom_http',
            'sms_api_url' => $s['sms_api_url'] ?? '',
            'sms_api_key' => $s['sms_api_key'] ?? '',
            'sms_sender_id' => $s['sms_sender_id'] ?? '',
        ]));
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'currency_symbol' => 'required|string|max:10',
            'currency_code' => 'required|string|max:10',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'enable_grade_class' => 'nullable|boolean',
            'enable_student_id' => 'nullable|boolean',
            'enable_card_number' => 'nullable|boolean',

            'enable_cash' => 'nullable|boolean',
            'cash_details' => 'nullable|string|max:500',
            'enable_card' => 'nullable|boolean',
            'card_details' => 'nullable|string|max:500',
            'enable_mobile_wallet' => 'nullable|boolean',
            'mobile_wallet_details' => 'nullable|string|max:500',

            'enable_pickup' => 'nullable|boolean',
            'enable_delivery' => 'nullable|boolean',
            'delivery_options' => 'nullable|array',

            'mail_host' => 'nullable|string|max:255',
            'mail_port' => 'nullable|string|max:10',
            'mail_username' => 'nullable|string|max:255',
            'mail_password' => 'nullable|string|max:255',
            'mail_encryption' => 'nullable|in:tls,ssl,none',
            'mail_from_address' => 'nullable|string|max:255',
            'mail_from_name' => 'nullable|string|max:255',

            'sms_enabled' => 'nullable|boolean',
            'sms_provider' => 'nullable|string|max:50',
            'sms_api_url' => 'nullable|string|max:500',
            'sms_api_key' => 'nullable|string|max:255',
            'sms_sender_id' => 'nullable|string|max:50',
        ]);

        $booleans = [
            'enable_grade_class', 'enable_student_id', 'enable_card_number',
            'enable_cash', 'enable_card', 'enable_mobile_wallet',
            'enable_pickup', 'enable_delivery', 'sms_enabled',
        ];
        foreach ($booleans as $b) {
            Setting::updateOrCreate(['key' => $b], ['value' => !empty($data[$b]) ? '1' : '0']);
        }

        if (isset($data['delivery_options'])) {
            Setting::updateOrCreate(['key' => 'delivery_options'], ['value' => json_encode($data['delivery_options'])]);
        }

        $strings = [
            'currency_symbol', 'currency_code', 'tax_rate',
            'cash_details', 'card_details', 'mobile_wallet_details',
            'mail_host', 'mail_port', 'mail_username', 'mail_password', 'mail_encryption', 'mail_from_address', 'mail_from_name',
            'sms_provider', 'sms_api_url', 'sms_api_key', 'sms_sender_id',
        ];
        foreach ($strings as $k) {
            if (array_key_exists($k, $data)) {
                Setting::updateOrCreate(['key' => $k], ['value' => (string) ($data[$k] ?? '')]);
            }
        }

        return $this->adminIndex();
    }
}