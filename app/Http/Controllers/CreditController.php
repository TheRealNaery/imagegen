<?php

namespace App\Http\Controllers;

use App\Credits\CreditLedger;
use App\Credits\CreditPack;
use App\Http\Requests\BuyCreditsRequest;
use App\Http\Resources\CreditTransactionResource;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CreditController extends Controller
{
    /**
     * Show the balance, what is held, the packs and the ledger.
     */
    public function index(Request $request): Response
    {
        return Inertia::render('Credits', [
            'transactions' => CreditTransactionResource::collection(
                $request->user()->creditTransactions()->latest('id')->paginate(20),
            ),
            'packs' => CreditPack::options(),
        ]);
    }

    /**
     * Add a test credit pack. This is a stand-in for a real checkout: no payment is taken.
     */
    public function store(BuyCreditsRequest $request, CreditLedger $ledger): RedirectResponse
    {
        $pack = $request->pack();

        $ledger->purchase($request->user(), $pack->nanos(), "Test credits: {$pack->label()} pack (no payment taken)");

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Added :amount in test credits.', ['amount' => $pack->label()])]);

        return back();
    }
}
