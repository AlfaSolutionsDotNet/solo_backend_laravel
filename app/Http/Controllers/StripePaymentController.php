<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

class StripePaymentController extends Controller
{
    private const PROFILE_AMOUNT = 100;

    public function createPaymentSheet(Request $request)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:1',
            'currency' => 'sometimes|in:usd',
            'purpose' => 'sometimes|in:profile_verification,featured_post',
        ]);
        $purpose = $data['purpose'] ?? 'featured_post';
        $amount = $purpose === 'profile_verification'
            ? self::PROFILE_AMOUNT : (int) round($data['amount'] * 100);
        $stripe = $this->stripe();
        try {
            $customer = $stripe->customers->create();
            $ephemeral = $stripe->ephemeralKeys->create(
                ['customer' => $customer->id],
                ['stripe_version' => config('services.stripe.version')]
            );
            $intent = $stripe->paymentIntents->create([
                'amount' => $amount,
                'currency' => 'usd',
                'customer' => $customer->id,
                'payment_method_types' => ['card'],
                'metadata' => [
                    'solo_user_id' => (string) $request->user()->id,
                    'solo_purpose' => $purpose,
                ],
            ]);

            return response()->json([
                'paymentIntent' => $intent->client_secret,
                'paymentIntentId' => $intent->id,
                'ephemeralKey' => $ephemeral->secret,
                'customer' => $customer->id,
                'amount' => $amount / 100,
                'currency' => 'usd',
            ]);
        } catch (ApiErrorException $e) {
            return response()->json(['message' => 'Payments are temporarily unavailable.'], 503);
        }
    }

    public function confirmProfileVerification(Request $request)
    {
        $data = $request->validate(['payment_intent' => 'required|string|max:255|starts_with:pi_']);
        $user = $request->user();
        try {
            $intent = $this->stripe()->paymentIntents->retrieve($data['payment_intent']);
        } catch (ApiErrorException $e) {
            return response()->json(['status' => false, 'message' => 'Payment could not be confirmed.'], 409);
        }

        if ($intent->status !== 'succeeded' || $intent->currency !== 'usd'
            || $intent->amount_received !== self::PROFILE_AMOUNT
            || ($intent->metadata->solo_user_id ?? null) !== (string) $user->id
            || ($intent->metadata->solo_purpose ?? null) !== 'profile_verification') {
            return response()->json(['status' => false, 'message' => 'Payment could not be confirmed.'], 409);
        }

        if ((int) $user->is_verified !== 3) {
            $user->is_verified = 2;
            $user->save();
        }

        return response()->json(['status' => true]);
    }

    private function stripe(): StripeClient
    {
        $secret = config('services.stripe.secret');
        abort_unless($secret, 503, 'Payments are temporarily unavailable.');
        return new StripeClient($secret);
    }
}
