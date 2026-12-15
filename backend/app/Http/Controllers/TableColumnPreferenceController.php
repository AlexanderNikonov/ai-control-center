<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TableColumnPreferenceController extends Controller
{
    private const TABLES = [
        'gpus' => ['name', 'uuid', 'pci', 'utilization', 'vram', 'temperature', 'power', 'pstate', 'pcie'],
        'requests' => ['started', 'model', 'api', 'status', 'client', 'queue', 'first_output', 'duration'],
        'model_compare' => ['model', 'status', 'context', 'prefill', 'decode', 'samples', 'transitions'],
    ];

    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'table' => ['required', 'string', Rule::in(array_keys(self::TABLES))],
        ]);
        $table = $validated['table'];
        $value = DB::table('user_preferences')
            ->where('user_id', $request->user()->id)
            ->where('key', "table_columns:{$table}")
            ->value('value');
        $stored = is_string($value) ? json_decode($value, true) : null;
        $visible = is_array($stored) ? ($stored['visible'] ?? null) : null;

        if (! $this->validVisibleColumns($visible, $table)) {
            $visible = self::TABLES[$table];
        }

        return response()->json(['success' => true, 'data' => ['table' => $table, 'visible' => $visible]]);
    }

    public function update(Request $request): JsonResponse
    {
        $validatedTable = $request->validate([
            'table' => ['required', 'string', Rule::in(array_keys(self::TABLES))],
        ]);
        $table = $validatedTable['table'];
        $validated = $request->validate([
            'visible' => ['required', 'array', 'min:1', 'max:'.count(self::TABLES[$table])],
            'visible.*' => ['required', 'string', 'distinct', Rule::in(self::TABLES[$table])],
        ]);
        $visible = array_values($validated['visible']);
        $now = now();
        DB::table('user_preferences')->upsert([[
            'user_id' => $request->user()->id,
            'key' => "table_columns:{$table}",
            'value' => json_encode(['visible' => $visible], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['user_id', 'key'], ['value', 'updated_at']);

        return response()->json(['success' => true, 'data' => ['table' => $table, 'visible' => $visible]]);
    }

    private function validVisibleColumns(mixed $visible, string $table): bool
    {
        if (! is_array($visible) || $visible === [] || count($visible) > count(self::TABLES[$table])) {
            return false;
        }

        return count(array_unique($visible)) === count($visible)
            && array_diff($visible, self::TABLES[$table]) === [];
    }
}
