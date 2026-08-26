-- Схема БД интеграции RetailCRM <-> Битрикс24 (SQLite).
--
-- Правила:
--   * во всех рабочих таблицах есть client_id — интеграция многоклиентская;
--   * очереди самописные: воркер помечает пачку как processing, обрабатывает,
--     переводит в done/error; зависшие записи возвращаются в работу по TTL;
--   * идемпотентность обеспечивается уникальными индексами, а не логикой воркера.
--
-- Применяется через tools/db_init.php (безопасно повторно: IF NOT EXISTS).

PRAGMA journal_mode = WAL;
PRAGMA foreign_keys = ON;

-- ---------------------------------------------------------------------------
-- Клиенты интеграции: один клиент = один магазин на RetailCRM.
-- Подключение нового клиента = строка в этой таблице, код не меняется.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS clients (
    id                INTEGER PRIMARY KEY AUTOINCREMENT,
    code              TEXT    NOT NULL UNIQUE,          -- fungiline
    title             TEXT    NOT NULL,
    active            INTEGER NOT NULL DEFAULT 1,

    -- RetailCRM
    crm_url           TEXT    NOT NULL,                 -- https://xxx.retailcrm.ru
    crm_api_key       TEXT    NOT NULL,
    crm_site          TEXT    NOT NULL DEFAULT '',      -- символьный код магазина (order[site])

    -- Битрикс24
    b24_url           TEXT    NOT NULL,                 -- входящий вебхук
    b24_token         TEXT    NOT NULL DEFAULT '',
    b24_app_token     TEXT    NOT NULL DEFAULT '',      -- application_token исходящего вебхука
    b24_category_id   INTEGER,                          -- воронка сделок колцентра

    settings          TEXT    NOT NULL DEFAULT '{}',    -- JSON: маппинг статусов и прочее
    created_at        TEXT    NOT NULL,
    updated_at        TEXT    NOT NULL
);

-- ---------------------------------------------------------------------------
-- Соответствия сущностей между системами.
-- kind: order | customer | product
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS entity_map (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    client_id        INTEGER NOT NULL REFERENCES clients(id),
    kind             TEXT    NOT NULL,
    b24_id           INTEGER,                           -- ID сделки/контакта/товара в Битрикс24
    crm_id           INTEGER,                           -- внутренний ID в RetailCRM
    crm_external_id  TEXT,                              -- внешний ID в RetailCRM
    match_key        TEXT,                              -- телефон / XML_ID — по чему сопоставили
    extra            TEXT    NOT NULL DEFAULT '{}',
    created_at       TEXT    NOT NULL,
    updated_at       TEXT    NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS ux_entity_map_b24
    ON entity_map (client_id, kind, b24_id) WHERE b24_id IS NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS ux_entity_map_crm
    ON entity_map (client_id, kind, crm_id) WHERE crm_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS ix_entity_map_key
    ON entity_map (client_id, kind, match_key);

-- ---------------------------------------------------------------------------
-- Узел 1: заказы, вытянутые из RetailCRM по API.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS orders_in (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    client_id        INTEGER NOT NULL REFERENCES clients(id),

    crm_order_id     INTEGER NOT NULL,
    crm_external_id  TEXT,
    crm_number       TEXT,
    crm_status       TEXT,
    crm_updated_at   TEXT,

    payload          TEXT    NOT NULL,                  -- JSON заказа целиком
    payload_hash     TEXT    NOT NULL,                  -- чтобы не гонять одно и то же

    status           TEXT    NOT NULL DEFAULT 'new',    -- new|processing|done|error|skipped
    attempts         INTEGER NOT NULL DEFAULT 0,
    locked_at        TEXT,
    last_error       TEXT,
    created_at       TEXT    NOT NULL,
    updated_at       TEXT    NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS ux_orders_in_order
    ON orders_in (client_id, crm_order_id);
CREATE INDEX IF NOT EXISTS ix_orders_in_queue
    ON orders_in (client_id, status, id);

-- ---------------------------------------------------------------------------
-- Узел 3: сырые исходящие вебхуки Битрикс24.
-- Пишем как есть и сразу отвечаем 200 — разбирает воркер.
-- Битрикс может доставить одно событие несколько раз, отсюда уникальный индекс.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS events_in (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    client_id        INTEGER REFERENCES clients(id),    -- NULL = портал не опознан

    event            TEXT    NOT NULL,                  -- ONCRMDEALADD / ONCRMDEALUPDATE
    entity_id        TEXT    NOT NULL,                  -- ID сделки
    ts               TEXT    NOT NULL DEFAULT '',
    member_id        TEXT    NOT NULL DEFAULT '',
    domain           TEXT    NOT NULL DEFAULT '',
    token_ok         INTEGER NOT NULL DEFAULT 0,

    raw              TEXT    NOT NULL,                  -- JSON исходного запроса
    remote_ip        TEXT,

    status           TEXT    NOT NULL DEFAULT 'new',
    attempts         INTEGER NOT NULL DEFAULT 0,
    locked_at        TEXT,
    last_error       TEXT,
    created_at       TEXT    NOT NULL,
    updated_at       TEXT    NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS ux_events_in_dedup
    ON events_in (member_id, event, entity_id, ts);
CREATE INDEX IF NOT EXISTS ix_events_in_queue
    ON events_in (status, id);

-- ---------------------------------------------------------------------------
-- Узлы 2 и 6: что нужно создать/обновить в Битрикс24.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS deals_out (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    client_id        INTEGER NOT NULL REFERENCES clients(id),
    orders_in_id     INTEGER REFERENCES orders_in(id),

    action           TEXT    NOT NULL DEFAULT 'create', -- create|update
    b24_deal_id      INTEGER,
    payload          TEXT    NOT NULL DEFAULT '{}',

    status           TEXT    NOT NULL DEFAULT 'new',
    attempts         INTEGER NOT NULL DEFAULT 0,
    locked_at        TEXT,
    last_error       TEXT,
    created_at       TEXT    NOT NULL,
    updated_at       TEXT    NOT NULL
);

CREATE INDEX IF NOT EXISTS ix_deals_out_queue
    ON deals_out (client_id, status, id);

-- ---------------------------------------------------------------------------
-- Узел 4: что нужно создать/обновить в RetailCRM.
-- Внешний ID заказа в RetailCRM = B24-<id сделки>, отсюда идемпотентность:
-- повтор вебхука приведёт к orders/{externalId}/edit, а не ко второму заказу.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS orders_out (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    client_id        INTEGER NOT NULL REFERENCES clients(id),
    events_in_id     INTEGER REFERENCES events_in(id),

    action           TEXT    NOT NULL DEFAULT 'create', -- create|update
    b24_deal_id      INTEGER NOT NULL,
    crm_order_id     INTEGER,
    crm_external_id  TEXT,
    payload          TEXT    NOT NULL DEFAULT '{}',

    status           TEXT    NOT NULL DEFAULT 'new',
    attempts         INTEGER NOT NULL DEFAULT 0,
    locked_at        TEXT,
    last_error       TEXT,
    created_at       TEXT    NOT NULL,
    updated_at       TEXT    NOT NULL
);

CREATE INDEX IF NOT EXISTS ix_orders_out_queue
    ON orders_out (client_id, status, id);
CREATE INDEX IF NOT EXISTS ix_orders_out_deal
    ON orders_out (client_id, b24_deal_id);

-- ---------------------------------------------------------------------------
-- Соответствие «сделка колцентра -> заказ клиента». Ведёт workerPushOrders.php:
-- по наличию строки он и решает, создавать заказ или править существующий.
-- response — ответ RetailCRM целиком, строкой: номер заказа, карточка
-- покупателя, менеджер и прочее, что понадобится на следующих этапах.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS deal_orders (
    deal_id          TEXT PRIMARY KEY,
    external_id      TEXT NOT NULL,
    order_id         INTEGER,
    order_number     TEXT,
    response         TEXT,
    created_at       TEXT NOT NULL,
    updated_at       TEXT NOT NULL
);

-- ---------------------------------------------------------------------------
-- Служебное хранилище: курсоры выборки из RetailCRM, метки времени и т.п.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS kv (
    client_id        INTEGER NOT NULL DEFAULT 0,
    k                TEXT    NOT NULL,
    v                TEXT    NOT NULL,
    updated_at       TEXT    NOT NULL,
    PRIMARY KEY (client_id, k)
);

-- ---------------------------------------------------------------------------
-- Журнал запусков воркеров: без shell это единственный способ понять,
-- работает ли крон и что он делал.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS runs (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    worker           TEXT    NOT NULL,
    client_id        INTEGER,
    started_at       TEXT    NOT NULL,
    finished_at      TEXT,
    processed        INTEGER NOT NULL DEFAULT 0,
    failed           INTEGER NOT NULL DEFAULT 0,
    note             TEXT
);

CREATE INDEX IF NOT EXISTS ix_runs_worker ON runs (worker, id);
