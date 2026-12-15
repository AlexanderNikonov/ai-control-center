<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GpuLabelControllerTest extends TestCase
{
    private User $owner;

    private User $other;

    private string $gpuUuid = 'GPU-12345678-abcd-1234';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);

        $this->owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password']);
        $this->other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'password']);
        $now = now();
        $serverId = '123e4567-e89b-12d3-a456-426614174010';
        DB::table('telemetry_servers')->insert([
            'id' => $serverId, 'hostname' => 'test-host', 'first_seen_at' => $now,
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('gpu_inventory')->insert([
            'server_id' => $serverId, 'gpu_uuid' => $this->gpuUuid, 'gpu_index' => 0,
            'name' => 'Test GPU', 'first_seen_at' => $now, 'last_seen_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function test_gpu_labels_are_authenticated_persistent_and_private_to_each_user(): void
    {
        self::assertSame(401, $this->getJson('/api/gpu/labels')->getStatusCode());

        $this->actingAs($this->owner)->putJson('/api/gpu/labels/'.$this->gpuUuid, ['label' => 'Верхний ряд — карта 1'])->assertOk();
        $this->actingAs($this->owner)->getJson('/api/gpu/labels')->assertOk()->assertJsonPath('data.labels.'.$this->gpuUuid, 'Верхний ряд — карта 1');
        $otherLabels = $this->actingAs($this->other)->getJson('/api/gpu/labels')->assertOk();
        self::assertIsObject(json_decode($otherLabels->getContent())->data->labels);

        $this->actingAs($this->owner)->putJson('/api/gpu/labels/'.$this->gpuUuid, ['label' => ''])->assertOk();
        $clearedLabels = $this->actingAs($this->owner)->getJson('/api/gpu/labels')->assertOk();
        self::assertIsObject(json_decode($clearedLabels->getContent())->data->labels);
    }

    public function test_unknown_gpu_and_invalid_labels_are_rejected(): void
    {
        $this->actingAs($this->owner)->putJson('/api/gpu/labels/GPU-not-in-inventory', ['label' => 'test'])->assertUnprocessable();
        $this->actingAs($this->owner)->putJson('/api/gpu/labels/'.$this->gpuUuid, ['label' => str_repeat('x', 65)])->assertUnprocessable();
        $this->actingAs($this->owner)->putJson('/api/gpu/labels/'.$this->gpuUuid, ['label' => "bad\nname"])->assertUnprocessable();
        self::assertSame(0, DB::table('user_preferences')->count());
    }
}
