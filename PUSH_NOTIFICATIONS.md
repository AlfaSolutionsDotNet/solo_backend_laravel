# SOlO push notification rollout

## Laravel

Use the same Laravel database, APP_KEY and cached configuration for the web process and workers. Keep the key stable so pending jobs remain decryptable. Verify the existing SOlO schema, including personal_access_tokens, saved_notifications, room_users and failed_jobs.

1. Enable FCM HTTP v1 for the mobile Firebase project. Configure FCM_CREDENTIALS with an absolute path to a private, readable service account JSON for that project with permission to send messages. Keep the file outside the public directory and source control.
2. Generate a private value with `openssl rand -hex 32`. Set CHAT_PUSH_SECRET on Laravel and store the same value as a Firebase Functions secret. Keep it out of Flutter, logs and Git. Keep both hosts' clocks synchronized.
3. POST_PUSH_GROUP_SECONDS defaults to 300. The first like or comment starts a separate window for that author, Post and activity type. The first worker to claim the summary closes the window. A late worker can extend it. A single participant is named. Larger groups show a count of distinct people. The in-app activity list stays granular.
4. Run the migration before routing traffic to the new release. From solo_backend_laravel run

```sh
php artisan migrate --force
php artisan config:cache
php artisan queue:restart
```

Run both of these as **separate continuously supervised processes**. Configure automatic restart after exits and deploys. Scale chat workers according to the age of the oldest ready job.

```sh
php artisan queue:work push --queue=chats --sleep=1 --timeout=45 --tries=7
php artisan queue:work push --queue=push --sleep=1 --timeout=45 --tries=7
```

If only one worker is available, use `--queue=chats,push`. A sustained chat backlog can delay other activity on that configuration. Run `php artisan schedule:run` every minute for daily event cleanup and fallback delivery. Each minute the scheduler starts a short worker for each queue. These workers exit when empty and stop taking jobs after 20 seconds. Scheduler-only delivery can add a minute of latency or more under load. Confirm both queues appear in `php artisan schedule:list`. Monitor ready jobs in push_jobs, failed_jobs, and function errors. Inspect `php artisan queue:failed` and retry a specific failed job with `php artisan queue:retry UUID` after resolving the cause. Retries can duplicate a notification when the provider accepted a request but the response was lost. FCM acceptance alone does not prove device delivery.

## Firebase and mobile

Check that Firebase project solo-e8462 matches both mobile builds. Verify iOS push provisioning and APNs credentials in Firebase. Deploy to the project containing the default Firestore chat database. Check the function region against database location before launch. Review Firestore rules for membership checks and permission to create the two new message fields pushSession and pushProof. Clients must never write the session token or its hash into Firestore.

From SOlO using Node 22 and the Firebase CLI run

```sh
cd functions
npm install
npm test
cd ..
firebase functions:secrets:set CHAT_PUSH_SECRET --project solo-e8462
firebase deploy --only functions:chatPush --project solo-e8462
```

The default CHAT_PUSH_URL is https://soloapp.dev/app_backend/api/push/chat. Override it in the Functions environment for other deployments. Use the final HTTPS endpoint with no redirects. It should reject unsigned requests and return 204 after accepting signed events. The trigger retries HTTP failures. Invalid message proofs and revoked senders are deliberately skipped.

Release the updated Flutter build to both senders and recipients. Earlier builds produce unsigned chat messages that the trigger ignores. Recipients must launch or log in to register a device. Only the active account on a device gets new pushes. The backend supports multiple signed-in devices per account.

## Device verification

- Use two signed-in accounts on physical Android and iOS devices with notification permission. Record message creation, worker and device timestamps. Repeat with foreground, background and terminated recipients. Tap each alert and verify the correct chat opens. Check that an open conversation stays quiet.
- Test a room with a muted member, a nonmember and a sender. Only other eligible members should see an alert. Check blocking, token rotation, account switching, logout and disabled notifications.
- Like and comment from multiple accounts. Repeat a comment from the same account. Verify one summary per type, unique counts and Post navigation. Check a second window and remove a like before delivery.
- Test follow, invitation, Reel activity, profile notices and an admin announcement. Confirm each destination. Stop a worker briefly in staging and verify the backlog drains after restart.

Device disconnection, OS restrictions, user permissions and provider outages can delay or prevent delivery. Keep the database inbox and Firestore chat history available independently of alerts.
