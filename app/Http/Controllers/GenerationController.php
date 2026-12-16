<?php

namespace App\Http\Controllers;

use App\Credits\CreditLedger;
use App\Credits\CreditPack;
use App\Credits\InsufficientCredits;
use App\Generations\StartGeneration;
use App\Http\Requests\EstimateGenerationRequest;
use App\Http\Requests\StoreGenerationRequest;
use App\Http\Requests\StoreReferenceUploadRequest;
use App\Http\Resources\GenerationResource;
use App\Pixelforge\Exceptions\PricingUnavailable;
use App\Pixelforge\PricingRepository;
use App\Pricing\ImageQuality;
use App\Pricing\ImageSize;
use App\Pricing\PricingCalculator;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    private const string PRICING_PAUSED = 'Pixelforge pricing is unavailable right now, so new generations are paused. Please try again shortly.';

    /**
     * Show the generate form and the user's generations, newest first.
     */
    public function index(Request $request): Response
    {
        return Inertia::render('Generate', [
            'generations' => GenerationResource::collection(
                $request->user()->generations()->latest('id')->paginate(12),
            ),
            'options' => [
                'sizes' => array_map(fn (ImageSize $size) => ['value' => $size->value, 'label' => $size->label()], ImageSize::cases()),
                'qualities' => array_map(fn (ImageQuality $quality) => ['value' => $quality->value, 'label' => $quality->label()], ImageQuality::cases()),
                'max_prompt_characters' => StoreGenerationRequest::MAX_PROMPT_CHARACTERS,
                'max_reference_images' => StoreGenerationRequest::MAX_REFERENCE_IMAGES,
                'uploads_enabled' => config()->boolean('app.reference_uploads'),
                'max_upload_megabytes' => StoreReferenceUploadRequest::MAX_MEGABYTES,
            ],
            'packs' => CreditPack::options(),
        ]);
    }

    /**
     * Price, hold and queue a new generation.
     */
    public function store(StoreGenerationRequest $request, StartGeneration $start): RedirectResponse
    {
        try {
            $generation = $start->handle(
                $request->user(),
                $request->string('prompt')->toString(),
                $request->enum('size', ImageSize::class) ?? ImageSize::Square,
                $request->enum('quality', ImageQuality::class) ?? ImageQuality::Medium,
                $request->referenceImages(),
            );
        } catch (PricingUnavailable) {
            return back()->withErrors(['pricing' => self::PRICING_PAUSED]);
        } catch (InsufficientCredits $exception) {
            return back()->withErrors(['credits' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Sent to Pixelforge. Up to :amount is held until it finishes.', [
                'amount' => Money::format($generation->estimate_max_nanos),
            ]),
        ]);

        return to_route('dashboard');
    }

    /**
     * The price range for what is in the form right now, and whether the user can afford it.
     */
    public function estimate(
        EstimateGenerationRequest $request,
        PricingRepository $pricing,
        PricingCalculator $calculator,
        CreditLedger $ledger,
    ): JsonResponse {
        try {
            $table = $pricing->current();
        } catch (PricingUnavailable) {
            return response()->json(['message' => self::PRICING_PAUSED], 503);
        }

        $estimate = $calculator->estimate(
            $request->string('prompt')->toString(),
            $request->enum('size', ImageSize::class) ?? ImageSize::Square,
            $request->enum('quality', ImageQuality::class) ?? ImageQuality::Medium,
            count($request->referenceImages()),
            $table,
        );
        $available = $ledger->available($request->user());

        return response()->json([
            'min' => Money::present($estimate->minPrice),
            'max' => Money::present($estimate->maxPrice),
            'tokens' => ['min' => $estimate->min->toArray(), 'max' => $estimate->max->toArray()],
            'rates' => $table->rates->toArray(),
            'available' => Money::present($available),
            'affordable' => $available >= $estimate->maxPrice,
        ]);
    }
}
