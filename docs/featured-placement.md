# Featured Explore placement

## Release

1. Deploy the Laravel changes and run `php artisan migrate --force` against the intended database. The migration adds `posts.featured_until` and a payment ledger in `featured_placements`.
2. In the Stripe account used by the app, subscribe the HTTPS endpoint `https://soloapp.dev/app_backend/api/stripe/featured` to `payment_intent.succeeded`. Set `STRIPE_FEATURED_WEBHOOK_SECRET` to the endpoint signing secret in the server environment and refresh cached configuration. Use separate test and live endpoints and keys. The webhook completes checkout if the app loses connectivity. A repeated delivery keeps the original expiry.
3. Release the Flutter build together with the backend. Older builds omit the post and scope in payment requests and cannot initiate new Featured purchases on this backend. Keep the existing Stripe publishable key and server secret in the same mode.

## Acceptance check in Stripe test mode

- Upload a public photo or video with a category and location. Purchase City and Country. Verify the confirmation appears after activation, and both matching location levels show the post in a large square. Check that State and World grant no paid priority. An unfiltered location means World.
- Feature a second post at the same level. Observe the first large square for two one-minute turns. Refresh to start a newly shuffled order. Each candidate should appear once per cycle. Actual impressions depend on viewer behavior.
- Check the wrong city and category, and search a caption keyword. Keyword results must stay newest first.
- Close the app after payment and verify successful webhook delivery activates the placement exactly once. A cancelled checkout should have no placement.
- At 24 hours after activation the post loses priority. It can still appear in a large square based on likes and comments. Confirm the public post remains searchable.
