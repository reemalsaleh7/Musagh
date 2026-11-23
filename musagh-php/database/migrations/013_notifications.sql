-- In-app notifications (the bell and the Support badge). Applied by database/migrate.php (once).
-- One row per RECIPIENT and event; read state is stored here per account (never only in the browser).
-- Only events that happen after this migration create rows: nothing old is turned into a "new" notification.
-- dedupe_key makes each event notify each recipient once, even when a request is retried.

CREATE TABLE IF NOT EXISTS notifications (
    id          BIGSERIAL PRIMARY KEY,
    account_id  BIGINT NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,   -- the recipient (its notifications go with it)
    shop_id     BIGINT REFERENCES shops(id) ON DELETE CASCADE,            -- the shop the event belongs to (NULL: platform)
    kind        TEXT NOT NULL CHECK (kind IN ('support_reply', 'support_ticket', 'approval_request', 'approval_decision')),
    ref_type    TEXT NOT NULL,                                -- support_ticket | discount | return
    ref_id      BIGINT NOT NULL,
    title_ar    TEXT NOT NULL,
    title_en    TEXT NOT NULL,
    body        TEXT NOT NULL DEFAULT '',
    link        TEXT NOT NULL,                                -- a local page, e.g. /support.php?id=12#reply-40
    dedupe_key  TEXT NOT NULL UNIQUE,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    read_at     TIMESTAMPTZ
);
CREATE INDEX IF NOT EXISTS notifications_recipient ON notifications (account_id, created_at DESC);
CREATE INDEX IF NOT EXISTS notifications_unread ON notifications (account_id) WHERE read_at IS NULL;
