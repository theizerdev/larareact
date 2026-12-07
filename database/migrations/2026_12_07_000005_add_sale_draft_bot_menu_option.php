<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('crm_bot_settings') || ! Schema::hasColumn('crm_bot_settings', 'menu_options')) {
            return;
        }

        foreach (DB::table('crm_bot_settings')->get(['id', 'menu_options']) as $setting) {
            $options = is_array($setting->menu_options)
                ? $setting->menu_options
                : json_decode((string) $setting->menu_options, true);
            if (
                ! is_array($options)
                || count($options) >= 10
                || collect($options)->contains(fn ($option) => ! is_array($option))
            ) {
                continue;
            }
            if (collect($options)->contains(fn ($option) => ($option['action_type'] ?? null) === 'sale_draft')) {
                continue;
            }

            $usedKeys = collect($options)->pluck('key')->map(fn ($key) => (string) $key)->all();
            $key = '1';
            while (in_array($key, $usedKeys, true)) {
                $key = (string) ((int) $key + 1);
            }

            $options[] = [
                'key' => $key,
                'label' => 'Crear pre-venta en borrador',
                'action_type' => 'sale_draft',
                'response_text' => '',
            ];
            DB::table('crm_bot_settings')->where('id', $setting->id)->update([
                'menu_options' => json_encode(array_values($options)),
            ]);
        }
    }

    public function down(): void
    {
        // Keep configured menu options intact during rollback.
    }
};
