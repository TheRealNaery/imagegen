<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\RegisterResponse as RegisterResponseContract;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * After sign-up, go to Generate. Fortify's default returns to the page the visitor
 * tried to open while signed out, and when that was the admin report, a brand-new
 * account landed on a page it can never open.
 */
class RegisterResponse implements RegisterResponseContract
{
    /**
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        $request->session()->forget('url.intended');

        return $request->wantsJson()
            ? new JsonResponse('', 201)
            : redirect(Fortify::redirects('register'));
    }
}
