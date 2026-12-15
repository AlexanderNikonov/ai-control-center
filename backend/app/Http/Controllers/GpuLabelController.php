<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GpuLabelController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $value = DB::table('user_preferences')
            ->where('user_id', $request->user()->id)
            ->where('key', 'gpu_labels')
            ->value('value');

        return response()->json([
            'success' => true,
            'data' => ['labels' => (object) ($value ? (json_decode($value, true) ?: []) : [])],
        ]);
    }

    public function update(Request $request, string $uuid): JsonResponse
    {
        $validated = $request->validate([
            'label' => ['present', 'nullable', 'string', 'max:64'],
        ]);

        $exists = DB::table('gpu_inventory')->where('gpu_uuid', $uuid)->exists();
        if (! $exists) {
            throw ValidationException::withMessages(['gpu_uuid' => 'Эта видеокарта не найдена в инвентаризации сервера.']);
        }

        $label = trim((string) ($validated['label'] ?? ''));
        if (preg_match('/[\x00-\x1F\x7F]/u', $label)) {
            throw ValidationException::withMessages(['label' => 'Название не должно содержать управляющие символы.']);
        }

        $labels = DB::transaction(function () use ($request, $uuid, $label): array {
            $userId = $request->user()->id;
            $preference = DB::table('user_preferences')->where('user_id', $userId)->where('key', 'gpu_labels')->lockForUpdate()->first();
            $labels = $preference ? (json_decode($preference->value, true) ?: []) : [];

            if ($label === '') {
                unset($labels[$uuid]);
            } else {
                $labels[$uuid] = $label;
            }

            $now = now();
            if ($preference) {
                DB::table('user_preferences')->where('id', $preference->id)->update([
                    'value' => json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('user_preferences')->insert([
                    'user_id' => $userId, 'key' => 'gpu_labels',
                    'value' => json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            return $labels;
        });

        return response()->json(['success' => true, 'data' => ['labels' => (object) $labels]]);
    }
}
