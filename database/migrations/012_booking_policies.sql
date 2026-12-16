CREATE TABLE IF NOT EXISTS type_booking_policies (
 type_id BIGINT UNSIGNED PRIMARY KEY,
 lead_hours SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 horizon_days SMALLINT UNSIGNED NOT NULL DEFAULT 90,
 buffer_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 reminder_hours SMALLINT UNSIGNED NOT NULL DEFAULT 24,
 FOREIGN KEY(type_id) REFERENCES consultation_types(id),
 CHECK(lead_hours<=168 AND horizon_days BETWEEN 1 AND 90 AND lead_hours<horizon_days*24),
 CHECK(buffer_minutes<=120 AND reminder_hours<=168)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS slot_buffers (
 slot_id BIGINT UNSIGNED PRIMARY KEY,
 minutes SMALLINT UNSIGNED NOT NULL,
 FOREIGN KEY(slot_id) REFERENCES consultation_slots(id),
 CHECK(minutes<=120)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
