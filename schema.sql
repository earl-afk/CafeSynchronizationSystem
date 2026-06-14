-- ══════════════════════════════════════════════
--  Brew & Co. — Complete Schema (FINAL FIX)
--  Drop all tables and re-create cleanly.
--  Import this file in phpMyAdmin to resolve
--  the "fetch_all() on bool" fatal error.
-- ══════════════════════════════════════════════

CREATE DATABASE IF NOT EXISTS brew_and_co CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE brew_and_co;

-- ── Drop in safe order (children first) ────────
DROP TABLE IF EXISTS contact_messages;
DROP TABLE IF EXISTS order_items;
DROP TABLE IF EXISTS orders;
DROP TABLE IF EXISTS reservations;
DROP TABLE IF EXISTS menu_items;
DROP TABLE IF EXISTS categories;
DROP TABLE IF EXISTS admins;
DROP TABLE IF EXISTS user_addresses;
DROP TABLE IF EXISTS users;
DROP VIEW  IF EXISTS menu_items_view;

-- ── Users (customers) ──────────────────────────
CREATE TABLE users (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(120)  NOT NULL,
    email       VARCHAR(180)  NOT NULL UNIQUE,
    phone       VARCHAR(30),
    password    VARCHAR(255)  NOT NULL,
    created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
);

-- ── Admins ─────────────────────────────────────
CREATE TABLE admins (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    username    VARCHAR(80)   NOT NULL UNIQUE,
    email       VARCHAR(180)  NOT NULL UNIQUE,
    password    VARCHAR(255)  NOT NULL,
    created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
);

-- Default admin account
-- Username : admin
-- Password : admin2025
-- The hash below is bcrypt for "admin2025".
-- To generate a fresh one: echo password_hash('admin2025', PASSWORD_BCRYPT);
INSERT INTO admins (username, email, password) VALUES (
    'admin',
    'admin@brewandco.ph',
    '$2y$10$zB5cZNT3edJek8nuKBONCOHDIk3NgQ5U7a1z4bGT.fcUeU4WuljGC'
);

-- ── Categories ─────────────────────────────────
CREATE TABLE categories (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(80)  NOT NULL,
    icon        VARCHAR(10)  DEFAULT '☕',
    sort_order  INT          DEFAULT 0
);

INSERT INTO categories (id, name, icon, sort_order) VALUES
(1, 'Espresso',  '☕', 1),
(2, 'Cold Brew', '🧊', 2),
(3, 'Matcha',    '🍵', 3),
(4, 'Pastries',  '🥐', 4),
(5, 'Meals',     '🍽️', 5),
(6, 'Merch',     '🛍️', 6);

-- ── Menu Items ─────────────────────────────────
-- base_price used by admin.php + order.php
-- `price` alias exposed via view below for index.php
CREATE TABLE menu_items (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    category_id    INT            NOT NULL,
    name           VARCHAR(150)   NOT NULL,
    description    TEXT,
    base_price     DECIMAL(10,2)  NOT NULL,
    price_small    DECIMAL(10,2)  DEFAULT NULL,
    price_medium   DECIMAL(10,2)  DEFAULT NULL,
    price_large    DECIMAL(10,2)  DEFAULT NULL,
    image_url      VARCHAR(500),
    shelf_location VARCHAR(80),
    is_featured    TINYINT(1)     DEFAULT 0,
    is_available   TINYINT(1)     DEFAULT 1,
    created_at     DATETIME       DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (category_id) REFERENCES categories(id)
);



-- View: exposes base_price AS price so index.php AND admin.php work unchanged
-- admin.php must query menu_items_view (not menu_items) for price to resolve
CREATE VIEW menu_items_view AS
    SELECT *, base_price AS price FROM menu_items;

-- Sample featured items (delete/replace via admin.php as needed)
INSERT INTO menu_items (category_id, name, description, base_price, price_small, price_medium, price_large, image_url, is_featured, is_available) VALUES
(1, 'Signature Espresso',  'Rich, bold single-origin espresso with a velvety crema.',            120.00, NULL,   NULL,   NULL,   'https://images.unsplash.com/photo-1510591509098-f4fdc6d0ff04?w=600', 1, 1),
(1, 'Spanish Latte',       'Creamy condensed-milk latte — our best-seller since day one.',        155.00, 135.00, 155.00, 175.00, 'https://images.unsplash.com/photo-1461023058943-07fcbe16d735?w=600', 1, 1),
(2, 'Classic Cold Brew',   'Slow-steeped 24 hrs for a smooth, naturally sweet finish.',           160.00, 140.00, 160.00, 185.00, 'https://images.unsplash.com/photo-1517701550927-30cf4ba1dba5?w=600', 1, 1),
(3, 'Matcha Oat Latte',    'Premium ceremonial matcha whisked into silky oat milk.',              160.00, 140.00, 160.00, 180.00, 'https://images.unsplash.com/photo-1515823662972-da6a2e4d3002?w=600', 1, 1),
(4, 'Butter Croissant',    'Flaky, golden croissant baked fresh every morning.',                   85.00, NULL,   NULL,   NULL,   'https://images.unsplash.com/photo-1555507036-ab1f4038808a?w=600', 1, 1),
(1, 'Caramel Macchiato',   'Vanilla-scented espresso layered with caramel drizzle.',             165.00, 145.00, 165.00, 185.00, 'https://images.unsplash.com/photo-1485808191679-5f86510bd9d2?w=600', 1, 1);

-- ── Orders ─────────────────────────────────────
CREATE TABLE orders (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    user_id          INT           DEFAULT NULL,
    customer_name    VARCHAR(120)  NOT NULL,
    customer_email   VARCHAR(180),
    customer_phone   VARCHAR(30),
    order_type       ENUM('pickup','delivery') DEFAULT 'pickup',
    delivery_address TEXT,
    total_amount     DECIMAL(10,2) NOT NULL,
    notes            TEXT,
    status           ENUM('pending','accepted','preparing','for_delivery','ready_pickup','completed','cancelled','refund_requested','refunded') DEFAULT 'pending',
    created_at       DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

-- ── Order Items ────────────────────────────────
CREATE TABLE order_items (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    order_id     INT           NOT NULL,
    menu_item_id INT           NOT NULL,
    size         ENUM('small','medium','large','regular') DEFAULT 'regular',
    quantity     INT           NOT NULL DEFAULT 1,
    unit_price   DECIMAL(10,2) NOT NULL,
    subtotal     DECIMAL(10,2) NOT NULL,
    FOREIGN KEY (order_id)     REFERENCES orders(id)     ON DELETE CASCADE,
    FOREIGN KEY (menu_item_id) REFERENCES menu_items(id)
);

-- ── Reservations ───────────────────────────────
CREATE TABLE reservations (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    user_id          INT          DEFAULT NULL,
    customer_name    VARCHAR(120) NOT NULL,
    customer_email   VARCHAR(180),
    customer_phone   VARCHAR(30),
    party_size       INT          DEFAULT 2,
    reservation_date DATE         NOT NULL,
    reservation_time TIME         NOT NULL,
    notes            TEXT,
    status           ENUM('pending','confirmed','cancelled') DEFAULT 'pending',
    created_at       DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    -- Prevent same email booking the same date+time slot twice
    UNIQUE KEY uq_res_email_date_time (customer_email, reservation_date, reservation_time)
);

-- ── User Addresses ─────────────────────────────
-- Multiple saved delivery addresses per user
CREATE TABLE user_addresses (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    user_id     INT           NOT NULL,
    label       VARCHAR(50)   NOT NULL DEFAULT 'Home',
    address     VARCHAR(500)  NOT NULL,
    is_default  TINYINT(1)    DEFAULT 0,
    created_at  DATETIME      DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- ── Notifications ─────────────────────────────
-- Stores per-user in-app notifications (order updates, invoices)
CREATE TABLE notifications (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT          NOT NULL,
    type       VARCHAR(40)  NOT NULL DEFAULT 'info',   -- 'invoice','order_update','general'
    title      VARCHAR(255) NOT NULL,
    message    TEXT,
    order_id   INT          DEFAULT NULL,
    is_read    TINYINT(1)   DEFAULT 0,
    created_at DATETIME     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id)  REFERENCES users(id)  ON DELETE CASCADE,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL
);

-- ── Contact Messages ───────────────────────────
-- Required by contact.php — was MISSING from the original schema,
-- causing a second silent failure on the Contact page.
CREATE TABLE contact_messages (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(120) NOT NULL,
    email      VARCHAR(180) NOT NULL,
    subject    VARCHAR(255),
    message    TEXT         NOT NULL,
    is_read    TINYINT(1)   DEFAULT 0,
    created_at DATETIME     DEFAULT CURRENT_TIMESTAMP
);

UPDATE admins 
SET password = '$2y$10$zB5cZNT3edJek8nuKBONCOHDIk3NgQ5U7a1z4bGT.fcUeU4WuljGC' 
WHERE username = 'admin';