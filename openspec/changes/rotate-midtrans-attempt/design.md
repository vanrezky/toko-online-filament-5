## Decisions

Keep each provider order ID mapped to the local transaction. Persist the attempt before making the Snap request. Serialize resume per order in Redis. Use the previous token to cancel unstarted Snap sessions and Core status and expiry for initiated payments. A missing Core transaction alone is insufficient evidence. Historical orders use their original UUID and may recover the Snap token from same-environment integration logs. Ambiguous provider responses stop rotation. Keep tokens encrypted in attempt storage and out of model serialization.

## Rollout

Apply the additive migration before deploying the code. Deploy checkout, reconciliation, and webhook consumers together before enabling new attempts.
