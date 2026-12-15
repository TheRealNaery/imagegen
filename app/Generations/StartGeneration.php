<?php

namespace App\Generations;

use App\Credits\CreditLedger;
use App\Credits\InsufficientCredits;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\Exceptions\PricingUnavailable;
use App\Pixelforge\PricingRepository;
use App\Pricing\ImageQuality;
use App\Pricing\ImageSize;
use App\Pricing\PricingCalculator;
use Illuminate\Support\Facades\DB;

/**
 * Takes a user's request for an image: prices it, checks they can afford the most it
 * could cost, saves it as pending (which holds that amount), and queues it for Pixelforge.
 */
final class StartGeneration
{
    public function __construct(
        private readonly PricingRepository $pricing,
        private readonly PricingCalculator $calculator,
        private readonly CreditLedger $ledger,
    ) {}

    /**
     * @param  list<string>  $referenceImages
     *
     * @throws PricingUnavailable when there is no pricing to estimate with
     * @throws InsufficientCredits when the available balance is below the maximum price
     */
    public function handle(User $user, string $prompt, ImageSize $size, ImageQuality $quality, array $referenceImages): Generation
    {
        $estimate = $this->calculator->estimate($prompt, $size, $quality, count($referenceImages), $this->pricing->current());

        return DB::transaction(function () use ($user, $prompt, $size, $quality, $referenceImages, $estimate) {
            // Lock the user so two submits at the same moment cannot spend the same credits.
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $available = $this->ledger->available($locked);

            if ($available < $estimate->maxPrice) {
                throw new InsufficientCredits($estimate->maxPrice, $available);
            }

            $generation = $locked->generations()->create([
                'prompt' => $prompt,
                'size' => $size,
                'quality' => $quality,
                'reference_images' => $referenceImages,
                'estimate_min_nanos' => $estimate->minPrice,
                'estimate_max_nanos' => $estimate->maxPrice,
            ]);

            // Queued after this transaction commits, so the job always finds the row.
            SubmitGenerationToPixelforge::dispatch($generation->id);

            return $generation;
        });
    }
}
