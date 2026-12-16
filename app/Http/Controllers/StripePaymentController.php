<?php

namespace App\Http\Controllers;

use App\Services\FeaturedPlacement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Stripe\Webhook;
use Stripe\Exception\SignatureVerificationException;

class StripePaymentController extends Controller
{
    private const PROFILE_AMOUNT = 100;

    public function createPaymentSheet(Request $request)
    {
        $data = $request->validate([
            'post_id' => 'required_unless:purpose,profile_verification|integer',
            'scopes' => 'required_unless:purpose,profile_verification|string|max:40',
            'amount' => 'required|numeric|min:1',
            'currency' => 'sometimes|in:usd',
            'stripe_mode' => 'sometimes|in:test,live',
            'purpose' => 'sometimes|in:profile_verification,featured_post',
        ]);
        $purpose = $data['purpose'] ?? 'featured_post';
        $amount = self::PROFILE_AMOUNT;
        $metadata = [];
        if ($purpose === 'featured_post') {
            $amount = FeaturedPlacement::price($data['scopes']);
            abort_unless($amount === (int) round($data['amount'] * 100), 422, 'Placement price changed.');
            $post = FeaturedPlacement::eligible($request->user()->id, $data['post_id'], $data['scopes']);
            abort_if($post->is_paid, 409, 'This post is already featured.');
            $metadata = ['solo_post_id' => (string) $post->id, 'solo_scopes' => $data['scopes']];
        }
        $secret = config('services.stripe.secret');
        if (isset($data['stripe_mode']) && $secret && !str_starts_with($secret, 'sk_'.$data['stripe_mode'].'_')
            && !str_starts_with($secret, 'rk_'.$data['stripe_mode'].'_')) {
            return response()->json(['code' => 'stripe_mode_mismatch',
                'message' => 'App and server payment modes do not match.'], 409);
        }
        $stripe = $this->stripe();
        try {
            // Featured purchases are one-time card payments without saved cards.
            $customer = $ephemeral = null;
            if ($purpose === 'profile_verification') {
                $customer = $stripe->customers->create();
                $ephemeral = $stripe->ephemeralKeys->create(
                    ['customer' => $customer->id],
                    ['stripe_version' => config('services.stripe.version')]
                );
            }
            $intent = $stripe->paymentIntents->create([
                'amount' => $amount,
                'currency' => 'usd',
                ...($customer ? ['customer' => $customer->id] : []),
                'payment_method_types' => ['card'],
                'metadata' => $metadata + [
                    'solo_user_id' => (string) $request->user()->id,
                    'solo_purpose' => $purpose,
                ],
            ]);

            return response()->json([
                'paymentIntent' => $intent->client_secret,
                'paymentIntentId' => $intent->id,
                'livemode' => $intent->livemode,
                'ephemeralKey' => $ephemeral?->secret,
                'customer' => $customer?->id,
                'amount' => $amount / 100,
                'currency' => 'usd',
            ]);
        } catch (ApiErrorException $e) {
            logger()->warning('Stripe checkout creation failed', [
                'type' => get_class($e), 'stripe_code' => $e->getStripeCode(),
                'request_id' => $e->getRequestId(), 'http_status' => $e->getHttpStatus(),
            ]);
            return response()->json(['message' => 'Payments are temporarily unavailable.'], 503);
        }
    }

    // Complete a paid placement even if the app closes during checkout.
    public function featuredWebhook(Request $request)
    {
        $secret = config('services.stripe.featured_webhook_secret');
        abort_unless($secret, 503);
        try {
            $event = Webhook::constructEvent($request->getContent(), $request->header('Stripe-Signature', ''), $secret);
        } catch (SignatureVerificationException | \UnexpectedValueException $e) {
            return response()->noContent(400);
        }
        if ($event->type === 'payment_intent.succeeded') {
            $intent = $event->data->object;
            $meta = $intent->metadata;
            if (($meta->solo_purpose ?? null) === 'featured_post' && isset($meta->solo_post_id)
                && !DB::table('featured_placements')->where('payment_intent', $intent->id)->exists()) {
                FeaturedPlacement::activate((int) $meta->solo_user_id, (int) $meta->solo_post_id, $intent);
            }
        }
        return response()->noContent();
    }

    public function confirmFeatured(Request $request)
    {
        $data = $request->validate([
            'post_id' => 'required|integer',
            'payment_intent' => 'required|string|max:255|starts_with:pi_',
        ]);
        try {
            $intent = $this->stripe()->paymentIntents->retrieve($data['payment_intent']);
        } catch (ApiErrorException $e) {
            return response()->json(['status' => false, 'message' => 'Payment could not be confirmed.'], 409);
        }
        $post = FeaturedPlacement::activate($request->user()->id, $data['post_id'], $intent);
        return response()->json(['status' => $post->is_paid, 'post_id' => $post->id,
            'featured_until' => $post->featured_until]);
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
