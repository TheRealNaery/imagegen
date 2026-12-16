<?php

use App\Models\ReferenceUpload;
use Illuminate\Console\Scheduling\Schedule;

it('removes uploads an hour after their links expire, and keeps the rest', function () {
    $old = ReferenceUpload::factory()->create(['created_at' => now()->subHours(25)->subMinute()]);
    // Its link has expired, but it is kept for the hour of margin.
    $expiredLink = ReferenceUpload::factory()->create(['created_at' => now()->subHours(24)->subMinute()]);
    $fresh = ReferenceUpload::factory()->create();

    $this->artisan('model:prune', ['--model' => [ReferenceUpload::class]])->assertSuccessful();

    expect(ReferenceUpload::query()->orderBy('id')->pluck('id')->all())->toBe([$expiredLink->id, $fresh->id])
        ->and(ReferenceUpload::find($old->id))->toBeNull();
});

it('is scheduled every hour', function () {
    $prune = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'model:prune'));

    expect($prune?->expression)->toBe('0 * * * *')
        ->and($prune?->command)->toContain('ReferenceUpload');
});
