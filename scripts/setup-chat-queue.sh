#!/usr/bin/env bash
# Run in Google Cloud Shell before deploying chatPush.
set -euo pipefail
export CLOUDSDK_CORE_PROJECT=solo-e8462
read -rp 'Laravel FCM service account client_email only > ' subscriber
[[ "$subscriber" =~ ^[a-zA-Z0-9._-]+@[a-zA-Z0-9.-]+\.gserviceaccount\.com$ ]] || exit 1
publisher=$(gcloud functions describe chatPush --gen2 --region=us-central1 --format='value(serviceConfig.serviceAccountEmail)')
test -n "$publisher"
gcloud services enable pubsub.googleapis.com
gcloud pubsub topics describe solo-chat-push >/dev/null 2>&1 || gcloud pubsub topics create solo-chat-push
gcloud pubsub subscriptions describe solo-chat-laravel >/dev/null 2>&1 || \
  gcloud pubsub subscriptions create solo-chat-laravel --topic=solo-chat-push --ack-deadline=120 --message-retention-duration=1d --expiration-period=never
test "$(gcloud pubsub subscriptions describe solo-chat-laravel --format='value(topic)')" = projects/solo-e8462/topics/solo-chat-push
gcloud pubsub topics add-iam-policy-binding solo-chat-push --member="serviceAccount:$publisher" --role=roles/pubsub.publisher
gcloud pubsub subscriptions add-iam-policy-binding solo-chat-laravel --member="serviceAccount:$subscriber" --role=roles/pubsub.subscriber
echo 'Chat queue ready'
