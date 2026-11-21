CREATE TABLE session_repair (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    sid text NOT NULL,
    device integer NOT NULL,
    session_key text NOT NULL,
    counterpart text,
    missing text NOT NULL CHECK (missing IN ('login','logout')),
    begins timestamptz NOT NULL,
    ends timestamptz NOT NULL CHECK (ends > begins),
    created timestamptz NOT NULL DEFAULT now(),
    UNIQUE (sid,device,session_key),
    UNIQUE (sid,device,counterpart),
    FOREIGN KEY (sid,device,session_key) REFERENCES signal_session,
    FOREIGN KEY (sid,device,counterpart) REFERENCES signal_session,
    CHECK (counterpart IS NULL OR (counterpart <> session_key AND missing='logout'))
);

-- Both attendance reports consume the same corrected timeline. The journal remains append-only.
CREATE VIEW attendance_signal AS
SELECT s.*, NULL::text AS repair FROM signal s WHERE NOT EXISTS (
    SELECT FROM session_repair r WHERE (r.sid,r.device,r.counterpart)=(s.sid,s.device,s.session_key)
)
UNION ALL
SELECT r.device, '@repair.' || r.id, r.missing, CASE r.missing WHEN 'login' THEN r.begins ELSE r.ends END,
    r.sid, r.session_key, r.created, CASE WHEN r.counterpart IS NULL THEN 'manual' ELSE 'paired' END
FROM session_repair r;

CREATE FUNCTION expire_session_repair() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE removed session_repair;
BEGIN
    IF TG_TABLE_NAME = 'signal' THEN
        IF NEW.kind IN ('sleep','resume') AND EXISTS (
            SELECT FROM session_repair r WHERE (r.sid,r.device,r.session_key)=(NEW.sid,NEW.device,NEW.session_key)
            AND NEW.happened > r.begins AND NEW.happened < r.ends
        ) THEN RETURN NULL; END IF;
    END IF;
    FOR removed IN DELETE FROM session_repair r WHERE r.sid=NEW.sid AND r.device=NEW.device
        AND (r.session_key=NEW.session_key OR r.counterpart=NEW.session_key)
        RETURNING r.*
    LOOP
        INSERT INTO audit(action, details) VALUES ('session-repair-expired', to_jsonb(removed) || jsonb_build_object('source',TG_TABLE_NAME));
    END LOOP;
    RETURN NULL;
END;
$$;
-- New boundaries or changes to the paired orphan invalidate the correction.
CREATE TRIGGER expire_repair_on_signal AFTER INSERT ON signal
    FOR EACH ROW EXECUTE FUNCTION expire_session_repair();
CREATE TRIGGER expire_repair_on_classification AFTER UPDATE OF service_at,duplicate_of ON signal_session
    FOR EACH ROW WHEN (OLD.service_at IS DISTINCT FROM NEW.service_at OR OLD.duplicate_of IS DISTINCT FROM NEW.duplicate_of)
    EXECUTE FUNCTION expire_session_repair();
