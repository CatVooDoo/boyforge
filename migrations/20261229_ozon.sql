ALTER TABLE orders
        ADD COLUMN IF NOT EXISTS ozon_key CHAR(36),
        ADD COLUMN IF NOT EXISTS ozon_payload TEXT,
        ADD COLUMN IF NOT EXISTS ozon_status VARCHAR(32),
        ADD COLUMN IF NOT EXISTS ozon_order_number VARCHAR(100),
        ADD COLUMN IF NOT EXISTS ozon_posting_number VARCHAR(100);

CREATE TABLE IF NOT EXISTS delivery_settings (
        id TINYINT PRIMARY KEY, fivepost BOOLEAN DEFAULT TRUE, ozon BOOLEAN DEFAULT FALSE,
        method_id BIGINT DEFAULT 0, weight_g INT DEFAULT 0, length_mm INT DEFAULT 0,
        width_mm INT DEFAULT 0, height_mm INT DEFAULT 0, synced_method BIGINT, synced_at DATETIME
    ) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS ozon_points (
        id BIGINT PRIMARY KEY, name VARCHAR(255), full_address TEXT, lat DOUBLE, lng DOUBLE,
        INDEX(lat,lng)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO delivery_settings (id) VALUES (1);
