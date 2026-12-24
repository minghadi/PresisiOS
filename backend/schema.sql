PRAGMA foreign_keys=ON;
CREATE TABLE IF NOT EXISTS role_permissions(role TEXT NOT NULL CHECK(role IN ('owner','manager','kasir','terapis','ob')), feature TEXT NOT NULL, level INTEGER NOT NULL CHECK(level IN (0,1,2)), PRIMARY KEY(role,feature));
CREATE TABLE IF NOT EXISTS access_revision(id INTEGER PRIMARY KEY CHECK(id=1),revision INTEGER NOT NULL DEFAULT 1);
INSERT OR IGNORE INTO access_revision(id) VALUES(1);
CREATE TABLE IF NOT EXISTS application_migrations(name TEXT PRIMARY KEY,applied_at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS products(id INTEGER PRIMARY KEY,name TEXT NOT NULL UNIQUE,price INTEGER NOT NULL CHECK(price>0),active INTEGER NOT NULL DEFAULT 1,version INTEGER NOT NULL DEFAULT 1,deleted_at TEXT);
CREATE TABLE IF NOT EXISTS branches(id INTEGER PRIMARY KEY, name TEXT NOT NULL, timezone TEXT NOT NULL DEFAULT 'Asia/Jakarta',logo_data TEXT,version INTEGER NOT NULL DEFAULT 1,deleted_at TEXT);
CREATE TABLE IF NOT EXISTS branch_logo_chunks(branch_id INTEGER NOT NULL REFERENCES branches,part INTEGER NOT NULL,chunk_data BLOB NOT NULL,PRIMARY KEY(branch_id,part));
CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT UNIQUE NOT NULL, password TEXT NOT NULL, role TEXT NOT NULL CHECK(role IN ('owner','manager','kasir','terapis','ob')), branch_id INTEGER REFERENCES branches, active INTEGER NOT NULL DEFAULT 1, version INTEGER NOT NULL DEFAULT 1, off_day INTEGER NOT NULL DEFAULT 6, shift_start TEXT NOT NULL DEFAULT '11:00', shift_end TEXT NOT NULL DEFAULT '20:00');
CREATE TABLE IF NOT EXISTS services(id INTEGER PRIMARY KEY, name TEXT NOT NULL, duration INTEGER NOT NULL CHECK(duration IN (0,30,60,90,120)), price INTEGER, active INTEGER NOT NULL DEFAULT 1, UNIQUE(name,duration));
CREATE TABLE IF NOT EXISTS branch_service_prices(branch_id INTEGER NOT NULL REFERENCES branches,service_id INTEGER NOT NULL REFERENCES services,price INTEGER CHECK(price>0),active INTEGER NOT NULL DEFAULT 1 CHECK(active IN (0,1)),version INTEGER NOT NULL DEFAULT 1,deleted_at TEXT,PRIMARY KEY(branch_id,service_id));
CREATE TABLE IF NOT EXISTS branch_product_prices(branch_id INTEGER NOT NULL REFERENCES branches,product_id INTEGER NOT NULL REFERENCES products,price INTEGER CHECK(price>0),active INTEGER NOT NULL DEFAULT 1 CHECK(active IN (0,1)),version INTEGER NOT NULL DEFAULT 1,deleted_at TEXT,PRIMARY KEY(branch_id,product_id));
CREATE TABLE IF NOT EXISTS skills(user_id INTEGER REFERENCES users, service_name TEXT NOT NULL, PRIMARY KEY(user_id,service_name));
CREATE TABLE IF NOT EXISTS therapist_services(user_id INTEGER NOT NULL REFERENCES users,service_id INTEGER NOT NULL REFERENCES services,PRIMARY KEY(user_id,service_id));
CREATE TABLE IF NOT EXISTS therapist_queue(branch_id INTEGER NOT NULL REFERENCES branches,day TEXT NOT NULL,revision INTEGER NOT NULL DEFAULT 0,PRIMARY KEY(branch_id,day));
CREATE TABLE IF NOT EXISTS therapist_queue_order(branch_id INTEGER NOT NULL REFERENCES branches,day TEXT NOT NULL,user_id INTEGER NOT NULL REFERENCES users,position INTEGER NOT NULL,PRIMARY KEY(branch_id,day,user_id),UNIQUE(branch_id,day,position));
CREATE TABLE IF NOT EXISTS rooms(id INTEGER PRIMARY KEY, branch_id INTEGER NOT NULL REFERENCES branches, name TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'tersedia', cleaned_at TEXT, UNIQUE(branch_id,name));
CREATE TABLE IF NOT EXISTS attendance(user_id INTEGER REFERENCES users, day TEXT NOT NULL, arrived TEXT NOT NULL, available INTEGER NOT NULL DEFAULT 1, last_turn TEXT, PRIMARY KEY(user_id,day));
CREATE TABLE IF NOT EXISTS exceptions(user_id INTEGER REFERENCES users, day TEXT NOT NULL, kind TEXT NOT NULL, reason TEXT NOT NULL, PRIMARY KEY(user_id,day));
CREATE TABLE IF NOT EXISTS cash(id INTEGER PRIMARY KEY, branch_id INTEGER NOT NULL REFERENCES branches, day TEXT NOT NULL, opening INTEGER NOT NULL, opened_by INTEGER REFERENCES users, closer_id INTEGER REFERENCES users, closed_at TEXT, actual INTEGER, expected INTEGER, reason TEXT);
CREATE UNIQUE INDEX IF NOT EXISTS one_open_cash ON cash(branch_id) WHERE closed_at IS NULL;
CREATE TABLE IF NOT EXISTS customers(id INTEGER PRIMARY KEY,branch_id INTEGER NOT NULL REFERENCES branches,name TEXT NOT NULL,name_key TEXT NOT NULL,phone TEXT NOT NULL DEFAULT '',phone_key TEXT NOT NULL DEFAULT '',created_at TEXT NOT NULL);
CREATE INDEX IF NOT EXISTS customers_name ON customers(branch_id,name_key);
CREATE INDEX IF NOT EXISTS customers_phone ON customers(branch_id,phone_key);
CREATE TABLE IF NOT EXISTS gift_vouchers(
    id INTEGER PRIMARY KEY,
    request_key TEXT NOT NULL UNIQUE,
    branch_id INTEGER NOT NULL REFERENCES branches,
    customer_id INTEGER NOT NULL REFERENCES customers,
    customer TEXT NOT NULL,
    phone TEXT NOT NULL DEFAULT '',
    code TEXT NOT NULL UNIQUE,
    expires_on TEXT,
    amount INTEGER NOT NULL CHECK(amount > 0),
    method TEXT NOT NULL CHECK(method IN ('tunai','qris','transfer','kartu')),
    tendered INTEGER NOT NULL CHECK(tendered >= amount),
    reference TEXT NOT NULL DEFAULT '',
    cash_id INTEGER REFERENCES cash,
    created_by INTEGER NOT NULL REFERENCES users,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS gift_vouchers_branch_date ON gift_vouchers(branch_id,created_at);
CREATE INDEX IF NOT EXISTS gift_vouchers_customer ON gift_vouchers(customer_id);
CREATE TABLE IF NOT EXISTS bookings(id INTEGER PRIMARY KEY, request_key TEXT UNIQUE NOT NULL, branch_id INTEGER NOT NULL REFERENCES branches, customer TEXT NOT NULL, phone TEXT NOT NULL DEFAULT '', service_id INTEGER REFERENCES services, service_name TEXT NOT NULL, duration INTEGER NOT NULL, price INTEGER NOT NULL, base_price INTEGER,addons_version INTEGER NOT NULL DEFAULT 1,addons TEXT NOT NULL DEFAULT '[]',discount INTEGER NOT NULL DEFAULT 0, therapist_id INTEGER REFERENCES users, room_id INTEGER REFERENCES rooms, planned TEXT NOT NULL, block_end TEXT NOT NULL, room_end TEXT NOT NULL, kind TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'menunggu', actual_start TEXT, actual_end TEXT, cancellation_reason TEXT, wash_at TEXT, created_by INTEGER REFERENCES users, created_at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS payments(id INTEGER PRIMARY KEY, booking_id INTEGER NOT NULL UNIQUE REFERENCES bookings, method TEXT NOT NULL, amount INTEGER NOT NULL, tendered INTEGER NOT NULL, reference TEXT NOT NULL DEFAULT '', cash_id INTEGER REFERENCES cash, created_by INTEGER REFERENCES users, created_at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS discounts(id INTEGER PRIMARY KEY, booking_id INTEGER REFERENCES bookings, amount INTEGER NOT NULL, reason TEXT NOT NULL, state TEXT NOT NULL DEFAULT 'menunggu', requested_by INTEGER REFERENCES users, decided_by INTEGER REFERENCES users, created_at TEXT NOT NULL, decided_at TEXT);
CREATE UNIQUE INDEX IF NOT EXISTS one_pending_discount ON discounts(booking_id) WHERE state='menunggu';
CREATE TABLE IF NOT EXISTS movements(id INTEGER PRIMARY KEY,cash_id INTEGER REFERENCES cash,amount INTEGER NOT NULL,reason TEXT NOT NULL,created_by INTEGER REFERENCES users,created_at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS audit(id INTEGER PRIMARY KEY,branch_id INTEGER REFERENCES branches,user_id INTEGER REFERENCES users,action TEXT NOT NULL,details TEXT NOT NULL,created_at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS login_attempts(key TEXT PRIMARY KEY, count INTEGER NOT NULL, since REAL NOT NULL);

CREATE TABLE IF NOT EXISTS ai_knowledge(id INTEGER PRIMARY KEY,title TEXT NOT NULL,body TEXT NOT NULL,audience TEXT NOT NULL,active INTEGER NOT NULL DEFAULT 1,updated_at TEXT NOT NULL);

CREATE TABLE IF NOT EXISTS studio_drafts(id INTEGER PRIMARY KEY,title TEXT NOT NULL,brief TEXT NOT NULL,platform TEXT NOT NULL,duration INTEGER NOT NULL,tone TEXT NOT NULL,goal TEXT NOT NULL,sources TEXT NOT NULL,script TEXT NOT NULL DEFAULT '',stage INTEGER NOT NULL DEFAULT 0,revision INTEGER NOT NULL DEFAULT 1,status TEXT NOT NULL DEFAULT 'draft',outputs TEXT NOT NULL DEFAULT '[]',created_by INTEGER NOT NULL,updated_at TEXT NOT NULL);

CREATE TABLE IF NOT EXISTS integration_credentials(provider TEXT PRIMARY KEY, encrypted BLOB NOT NULL, suffix TEXT NOT NULL, updated_at TEXT NOT NULL);

CREATE TABLE IF NOT EXISTS hrd_rates(
    branch_id INTEGER NOT NULL REFERENCES branches,
    effective_from TEXT NOT NULL,
    commission_basis_points INTEGER NOT NULL CHECK(commission_basis_points BETWEEN 0 AND 10000),
    daily_allowance INTEGER NOT NULL CHECK(daily_allowance >= 0),
    updated_by INTEGER NOT NULL REFERENCES users,
    updated_at TEXT NOT NULL,
    PRIMARY KEY(branch_id,effective_from)
);
CREATE TABLE IF NOT EXISTS hrd_violations(
    id INTEGER PRIMARY KEY,
    request_key TEXT NOT NULL UNIQUE,
    branch_id INTEGER NOT NULL REFERENCES branches,
    employee_id INTEGER NOT NULL REFERENCES users,
    occurred_on TEXT NOT NULL,
    description TEXT NOT NULL,
    amount INTEGER NOT NULL CHECK(amount >= 0),
    created_by INTEGER NOT NULL REFERENCES users,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS hrd_violations_period ON hrd_violations(branch_id,occurred_on,employee_id);
CREATE TABLE IF NOT EXISTS hrd_therapist_commissions(
    user_id INTEGER NOT NULL REFERENCES users,
    effective_from TEXT NOT NULL,
    commission_basis_points INTEGER NOT NULL CHECK(commission_basis_points BETWEEN 0 AND 10000),
    updated_by INTEGER NOT NULL REFERENCES users,
    updated_at TEXT NOT NULL,
    PRIMARY KEY(user_id,effective_from)
);

CREATE TABLE IF NOT EXISTS customer_note_changes(
    id INTEGER PRIMARY KEY,
    customer_id INTEGER NOT NULL REFERENCES customers,
    booking_id INTEGER REFERENCES bookings,
    revision INTEGER NOT NULL CHECK(revision > 0),
    before_text TEXT NOT NULL,
    after_text TEXT NOT NULL,
    user_id INTEGER NOT NULL REFERENCES users,
    actor_name TEXT NOT NULL,
    created_at TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS customer_profile_note_revision ON customer_note_changes(customer_id,revision) WHERE booking_id IS NULL;
CREATE UNIQUE INDEX IF NOT EXISTS customer_visit_note_revision ON customer_note_changes(booking_id,revision) WHERE booking_id IS NOT NULL;
CREATE TRIGGER IF NOT EXISTS customer_notes_no_update BEFORE UPDATE ON customer_note_changes BEGIN SELECT RAISE(ABORT,'Log catatan tidak dapat diubah'); END;
CREATE TRIGGER IF NOT EXISTS customer_notes_no_delete BEFORE DELETE ON customer_note_changes WHEN NOT EXISTS(SELECT 1 FROM customers c JOIN branches b ON b.id=c.branch_id WHERE c.id=OLD.customer_id AND b.deleted_at LIKE 'purging:%') BEGIN SELECT RAISE(ABORT,'Log catatan tidak dapat dihapus'); END;

CREATE TABLE IF NOT EXISTS inventory_items(id INTEGER PRIMARY KEY,branch_id INTEGER NOT NULL REFERENCES branches,name TEXT NOT NULL,unit TEXT NOT NULL,active INTEGER NOT NULL DEFAULT 1,version INTEGER NOT NULL DEFAULT 1,UNIQUE(branch_id,name));
CREATE TABLE IF NOT EXISTS inventory_movements(id INTEGER PRIMARY KEY,request_key TEXT NOT NULL UNIQUE,payload_hash TEXT NOT NULL,branch_id INTEGER NOT NULL REFERENCES branches,item_id INTEGER NOT NULL REFERENCES inventory_items,direction TEXT NOT NULL CHECK(direction IN ('in','out')),quantity_milli INTEGER NOT NULL CHECK(quantity_milli>0),day TEXT NOT NULL,pic_id INTEGER NOT NULL REFERENCES users,pic_name TEXT NOT NULL,item_name TEXT NOT NULL,unit TEXT NOT NULL,note TEXT NOT NULL DEFAULT '',created_by INTEGER NOT NULL REFERENCES users,created_at TEXT NOT NULL);
CREATE INDEX IF NOT EXISTS inventory_branch_day ON inventory_movements(branch_id,day,id);
CREATE INDEX IF NOT EXISTS inventory_item_day ON inventory_movements(item_id,day,id);

-- WhatsApp inbox (Baileys)
CREATE TABLE IF NOT EXISTS whatsapp_accounts(id INTEGER PRIMARY KEY,branch_id INTEGER NOT NULL UNIQUE REFERENCES branches,instance_key VARCHAR(64) NOT NULL UNIQUE,desired_state VARCHAR(16) NOT NULL DEFAULT 'stopped',connection_status VARCHAR(24) NOT NULL DEFAULT 'disconnected',epoch INTEGER NOT NULL DEFAULT 1,version INTEGER NOT NULL DEFAULT 1,account_phone VARCHAR(40),account_jid VARCHAR(191),display_name VARCHAR(255),qr_data TEXT,qr_expires_at VARCHAR(32),last_error VARCHAR(255),heartbeat_at VARCHAR(32),connected_at VARCHAR(32),last_message_at VARCHAR(32),messages_cleared_at VARCHAR(32),changed_by INTEGER REFERENCES users,updated_at VARCHAR(32) NOT NULL);
CREATE TABLE IF NOT EXISTS whatsapp_auth(account_id INTEGER NOT NULL REFERENCES whatsapp_accounts,category VARCHAR(64) NOT NULL,key_id VARCHAR(255) NOT NULL,value_data BLOB NOT NULL,PRIMARY KEY(account_id,category,key_id));
CREATE TABLE IF NOT EXISTS whatsapp_contacts(account_id INTEGER NOT NULL REFERENCES whatsapp_accounts,jid VARCHAR(191) NOT NULL,phone VARCHAR(40) NOT NULL DEFAULT '',display_name VARCHAR(255) NOT NULL DEFAULT '',updated_at VARCHAR(32) NOT NULL,PRIMARY KEY(account_id,jid));
CREATE TABLE IF NOT EXISTS whatsapp_messages(id INTEGER PRIMARY KEY,account_id INTEGER NOT NULL REFERENCES whatsapp_accounts,branch_id INTEGER NOT NULL REFERENCES branches,chat_jid VARCHAR(191) NOT NULL,message_key VARCHAR(128) NOT NULL,direction VARCHAR(16) NOT NULL DEFAULT 'incoming',sender_jid VARCHAR(191) NOT NULL,sender_phone VARCHAR(40) NOT NULL DEFAULT '',sender_name VARCHAR(255) NOT NULL DEFAULT '',recipient_phone VARCHAR(40) NOT NULL DEFAULT '',chat_kind VARCHAR(16) NOT NULL,message_type VARCHAR(80) NOT NULL,body TEXT NOT NULL,sent_at VARCHAR(32) NOT NULL,received_at VARCHAR(32) NOT NULL,source VARCHAR(16) NOT NULL,media_status VARCHAR(24) NOT NULL DEFAULT 'none',media_mime VARCHAR(160),media_name VARCHAR(255),media_bytes INTEGER,media_sha256 VARCHAR(64),media_attempts INTEGER NOT NULL DEFAULT 0,deleted_at VARCHAR(32),UNIQUE(account_id,chat_jid,message_key,sender_jid));
CREATE TABLE IF NOT EXISTS whatsapp_message_parts(message_id INTEGER NOT NULL REFERENCES whatsapp_messages,kind VARCHAR(8) NOT NULL,part INTEGER NOT NULL,chunk_data BLOB NOT NULL,PRIMARY KEY(message_id,kind,part));
CREATE INDEX IF NOT EXISTS whatsapp_messages_branch ON whatsapp_messages(branch_id,id);
CREATE INDEX IF NOT EXISTS whatsapp_messages_phone ON whatsapp_messages(branch_id,sender_phone,id);
CREATE INDEX IF NOT EXISTS whatsapp_messages_chat ON whatsapp_messages(account_id,chat_jid,id);
