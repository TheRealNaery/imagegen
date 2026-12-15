<?php

use App\Credits\CreditLedger;
use App\Generations\GenerationStateMachine;
use App\Generations\GenerationStatus;
use App\Generations\TransitionResult;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\GenerationSnapshot;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\Fixtures\Pixelforge;

// The succeeded fixture: 12 text, 765 image, 6,450 output, 3,184 reasoning tokens.
// Cost = 12x5,000 + 765x10,000 + 6,450x40,000 + 3,184x12,500 = 305,510,000 nanodollars.
const FIXTURE_COST = 305_510_000;
const FIXTURE_PRICE = 381_887_500; // x 1.25

function snapshot(string $status, array $overrides = []): GenerationSnapshot
{
    return GenerationSnapshot::fromArray(Pixelforge::generation($status, $overrides));
}

beforeEach(function () {
    $this->machine = app(GenerationStateMachine::class);
    $this->user = User::factory()->withBalance(10_000_000_000)->create(); // $10
    $this->generation = Generation::factory()->for($this->user)->create([
        'estimate_min_nanos' => 300_000_000,
        'estimate_max_nanos' => 500_000_000,
    ]);
});

it('moves forward through queued and processing to succeeded and charges once, exactly', function () {
    expect($this->machine->apply($this->generation, snapshot('queued')))->toBe(TransitionResult::Applied)
        ->and($this->machine->apply($this->generation, snapshot('processing')))->toBe(TransitionResult::Applied)
        ->and($this->machine->apply($this->generation, snapshot('succeeded')))->toBe(TransitionResult::Applied);

    $generation = $this->generation->fresh();
    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->provider_id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and($generation->provider_cost_nanos)->toBe(FIXTURE_COST)
        ->and($generation->charge_nanos)->toBe(FIXTURE_PRICE)
        ->and($generation->reasoning_tokens)->toBe(3184)
        ->and($generation->completed_at?->toIso8601ZuluString())->toBe('2026-11-04T14:03:29Z')
        ->and($generation->image_url)->not->toBeNull()
        ->and($this->user->fresh()->balance_nanos)->toBe(10_000_000_000 - FIXTURE_PRICE)
        ->and(CreditTransaction::where('generation_id', $generation->id)->sole()->amount_nanos)->toBe(-FIXTURE_PRICE);
});

it('releases the hold when the generation finishes', function () {
    $ledger = app(CreditLedger::class);
    expect($ledger->held($this->user))->toBe(500_000_000);

    $this->machine->apply($this->generation, snapshot('succeeded'));

    expect($ledger->held($this->user->fresh()))->toBe(0)
        ->and($ledger->available($this->user->fresh()))->toBe(10_000_000_000 - FIXTURE_PRICE);
});

it('ignores a second success report, so a webhook plus a poll still charge once', function () {
    $this->machine->apply($this->generation, snapshot('succeeded'));

    expect($this->machine->apply($this->generation, snapshot('succeeded')))->toBe(TransitionResult::Ignored)
        ->and(CreditTransaction::count())->toBe(1)
        ->and($this->user->fresh()->balance_nanos)->toBe(10_000_000_000 - FIXTURE_PRICE);
});

it('never moves a generation backwards', function () {
    $this->machine->apply($this->generation, snapshot('succeeded'));

    expect($this->machine->apply($this->generation, snapshot('processing')))->toBe(TransitionResult::Ignored)
        ->and($this->machine->apply($this->generation, snapshot('queued')))->toBe(TransitionResult::Ignored)
        ->and($this->generation->fresh()->status)->toBe(GenerationStatus::Succeeded);
});

it('ignores queued arriving after processing', function () {
    $this->machine->apply($this->generation, snapshot('processing'));

    expect($this->machine->apply($this->generation, snapshot('queued')))->toBe(TransitionResult::Ignored)
        ->and($this->generation->fresh()->status)->toBe(GenerationStatus::Processing);
});

it('never turns a success into a failure, or a failure into a success', function () {
    $this->machine->apply($this->generation, snapshot('failed'));

    expect($this->machine->apply($this->generation, snapshot('succeeded')))->toBe(TransitionResult::Ignored)
        ->and($this->generation->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and(CreditTransaction::count())->toBe(0);
});

it('makes a failed generation free and releases its hold', function () {
    $this->machine->apply($this->generation, snapshot('failed'));

    $generation = $this->generation->fresh();
    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->charge_nanos)->toBe(0)
        ->and($generation->provider_cost_nanos)->toBe(0)
        ->and($generation->error_code)->toBe('generation_failed')
        ->and(CreditTransaction::count())->toBe(0)
        ->and($this->user->fresh()->balance_nanos)->toBe(10_000_000_000)
        ->and(app(CreditLedger::class)->held($this->user->fresh()))->toBe(0);
});

it('accepts a final status straight from pending, for a webhook that beats the create response', function () {
    expect($this->generation->status)->toBe(GenerationStatus::Pending);

    $this->machine->apply($this->generation, snapshot('succeeded'));
    // The create call now returns its 202 "queued" body: it must not drag the row back.
    $late = $this->machine->apply($this->generation, snapshot('queued'));

    expect($late)->toBe(TransitionResult::Ignored)
        ->and($this->generation->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and(CreditTransaction::count())->toBe(1);
});

it('bills at the rates fixed on the generation, not the current price list', function () {
    $this->machine->apply($this->generation, snapshot('succeeded', [
        'rates' => [
            'input_text_tokens' => '10.00',
            'input_image_tokens' => '20.00',
            'output_tokens' => '80.00',
            'reasoning_tokens' => '25.00',
        ],
    ]));

    expect($this->generation->fresh()->provider_cost_nanos)->toBe(2 * FIXTURE_COST);
});

it('refuses a success without usage and changes nothing', function () {
    $broken = snapshot('succeeded', ['usage' => null]);

    expect(fn () => $this->machine->apply($this->generation, $broken))->toThrow(InvalidArgumentException::class)
        ->and($this->generation->fresh()->status)->toBe(GenerationStatus::Pending)
        ->and(CreditTransaction::count())->toBe(0);
});

it('lets the database refuse a second charge for the same generation', function () {
    $this->machine->apply($this->generation, snapshot('succeeded'));

    expect(fn () => app(CreditLedger::class)->charge($this->generation->fresh(), 1))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('fails a pending generation that Pixelforge refused, for free', function () {
    $result = $this->machine->failBeforeAcceptance($this->generation, 'content_policy_violation', 'The prompt was rejected.');

    expect($result)->toBe(TransitionResult::Applied)
        ->and($this->generation->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and($this->generation->fresh()->charge_nanos)->toBe(0);
});

it('does not fail a generation that Pixelforge has already accepted', function () {
    $this->machine->apply($this->generation, snapshot('processing'));

    expect($this->machine->failBeforeAcceptance($this->generation, 'provider_busy', 'Busy.'))->toBe(TransitionResult::Ignored)
        ->and($this->generation->fresh()->status)->toBe(GenerationStatus::Processing);
});

it('takes Pixelforge\'s word over our own give-up, so an image it billed is charged', function () {
    // The reconciler gave up after Pixelforge never answered; it may still have made the image.
    $this->machine->failBeforeAcceptance($this->generation, GenerationStateMachine::GAVE_UP, 'We could not get an answer from Pixelforge.');

    expect($this->machine->apply($this->generation, snapshot('succeeded')))->toBe(TransitionResult::Applied);

    $generation = $this->generation->fresh();
    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->charge_nanos)->toBe(FIXTURE_PRICE)
        ->and($generation->error_code)->toBeNull()
        ->and($generation->error_message)->toBeNull()
        ->and(CreditTransaction::sole()->amount_nanos)->toBe(-FIXTURE_PRICE);
});

it('does not overturn a refusal Pixelforge gave us, only our own give-up', function () {
    $this->machine->failBeforeAcceptance($this->generation, 'content_policy_violation', 'Refused.');

    expect($this->machine->apply($this->generation, snapshot('succeeded')))->toBe(TransitionResult::Ignored)
        ->and($this->generation->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and(CreditTransaction::count())->toBe(0);
});
