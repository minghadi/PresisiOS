-- MySQL 8.0.16+ / MariaDB 10.6+. Monetary values remain integer rupiah; timestamps retain WIB text.
-- Generated nullable unique keys preserve the partial-index rules used by SQLite/PostgreSQL.
CREATE TABLE IF NOT EXISTS role_permissions(role VARCHAR(16) NOT NULL CHECK(role IN ('owner','manager','kasir','terapis','ob')), feature VARCHAR(64) NOT NULL, level INTEGER NOT NULL CHECK(level IN (0,1,2)), PRIMARY KEY(role,feature)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS access_revision(id INTEGER PRIMARY KEY CHECK(id=1),revision INTEGER NOT NULL DEFAULT 1) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS application_migrations(name VARCHAR(255) PRIMARY KEY,applied_at VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS products(id INTEGER AUTO_INCREMENT PRIMARY KEY,name VARCHAR(255) NOT NULL UNIQUE,price INTEGER NOT NULL CHECK(price>0),active INTEGER NOT NULL DEFAULT 1,version INTEGER NOT NULL DEFAULT 1,deleted_at VARCHAR(32)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS branches(id INTEGER AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) NOT NULL, timezone VARCHAR(64) NOT NULL DEFAULT 'Asia/Jakarta',logo_data MEDIUMTEXT,version INTEGER NOT NULL DEFAULT 1,deleted_at VARCHAR(32)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS branch_logo_chunks(branch_id INTEGER NOT NULL,part INTEGER NOT NULL,chunk_data BLOB NOT NULL,PRIMARY KEY(branch_id,part),FOREIGN KEY(branch_id) REFERENCES branches(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS users(id INTEGER AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) NOT NULL, email VARCHAR(255) UNIQUE NOT NULL, password VARCHAR(255) NOT NULL, role VARCHAR(16) NOT NULL CHECK(role IN ('owner','manager','kasir','terapis','ob')), branch_id INTEGER, active INTEGER NOT NULL DEFAULT 1, version INTEGER NOT NULL DEFAULT 1, off_day INTEGER NOT NULL DEFAULT 6, shift_start VARCHAR(5) NOT NULL DEFAULT '11:00', shift_end VARCHAR(5) NOT NULL DEFAULT '20:00',skills_version INTEGER NOT NULL DEFAULT 1,FOREIGN KEY (branch_id) REFERENCES branches(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS services(id INTEGER AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) NOT NULL, duration INTEGER NOT NULL CHECK(duration IN (0,30,60,90,120)), price INTEGER, active INTEGER NOT NULL DEFAULT 1, UNIQUE(name,duration),version INTEGER NOT NULL DEFAULT 1,deleted_at VARCHAR(32)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS branch_service_prices(branch_id INTEGER NOT NULL,service_id INTEGER NOT NULL,price INTEGER CHECK(price>0),active INTEGER NOT NULL DEFAULT 1 CHECK(active IN (0,1)),version INTEGER NOT NULL DEFAULT 1,deleted_at VARCHAR(32),PRIMARY KEY(branch_id,service_id),FOREIGN KEY(branch_id) REFERENCES branches(id),FOREIGN KEY(service_id) REFERENCES services(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS branch_product_prices(branch_id INTEGER NOT NULL,product_id INTEGER NOT NULL,price INTEGER CHECK(price>0),active INTEGER NOT NULL DEFAULT 1 CHECK(active IN (0,1)),version INTEGER NOT NULL DEFAULT 1,deleted_at VARCHAR(32),PRIMARY KEY(branch_id,product_id),FOREIGN KEY(branch_id) REFERENCES branches(id),FOREIGN KEY(product_id) REFERENCES products(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS skills(user_id INTEGER, service_name VARCHAR(255) NOT NULL, PRIMARY KEY(user_id,service_name),FOREIGN KEY (user_id) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS therapist_services(user_id INTEGER NOT NULL,service_id INTEGER NOT NULL,PRIMARY KEY(user_id,service_id),FOREIGN KEY (user_id) REFERENCES users(id),FOREIGN KEY (service_id) REFERENCES services(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS therapist_queue(branch_id INTEGER NOT NULL,day VARCHAR(10) NOT NULL,revision INTEGER NOT NULL DEFAULT 0,PRIMARY KEY(branch_id,day),FOREIGN KEY (branch_id) REFERENCES branches(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS therapist_queue_order(branch_id INTEGER NOT NULL,day VARCHAR(10) NOT NULL,user_id INTEGER NOT NULL,position INTEGER NOT NULL,PRIMARY KEY(branch_id,day,user_id),UNIQUE(branch_id,day,position),FOREIGN KEY (branch_id) REFERENCES branches(id),FOREIGN KEY (user_id) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS rooms(id INTEGER AUTO_INCREMENT PRIMARY KEY, branch_id INTEGER NOT NULL, name VARCHAR(255) NOT NULL, status VARCHAR(32) NOT NULL DEFAULT 'tersedia', cleaned_at VARCHAR(32), UNIQUE(branch_id,name),FOREIGN KEY (branch_id) REFERENCES branches(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS attendance(user_id INTEGER, day VARCHAR(10) NOT NULL, arrived VARCHAR(32) NOT NULL, available INTEGER NOT NULL DEFAULT 1, last_turn VARCHAR(32), PRIMARY KEY(user_id,day),FOREIGN KEY (user_id) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS exceptions(user_id INTEGER, day VARCHAR(10) NOT NULL, kind VARCHAR(32) NOT NULL, reason LONGTEXT NOT NULL, PRIMARY KEY(user_id,day),FOREIGN KEY (user_id) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS cash(id INTEGER AUTO_INCREMENT PRIMARY KEY, branch_id INTEGER NOT NULL, day VARCHAR(10) NOT NULL, opening INTEGER NOT NULL, opened_by INTEGER, closer_id INTEGER, closed_at VARCHAR(32), actual INTEGER, expected INTEGER, reason LONGTEXT,open_branch_id INTEGER GENERATED ALWAYS AS (CASE WHEN closed_at IS NULL THEN branch_id ELSE NULL END) STORED,UNIQUE KEY one_open_cash(open_branch_id),FOREIGN KEY (branch_id) REFERENCES branches(id),FOREIGN KEY (opened_by) REFERENCES users(id),FOREIGN KEY (closer_id) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS customers(id INTEGER AUTO_INCREMENT PRIMARY KEY,branch_id INTEGER NOT NULL,name VARCHAR(255) NOT NULL,name_key VARCHAR(255) NOT NULL,phone VARCHAR(80) NOT NULL DEFAULT '',phone_key VARCHAR(80) NOT NULL DEFAULT '',created_at VARCHAR(32) NOT NULL,KEY customers_name(branch_id,name_key),KEY customers_phone(branch_id,phone_key),FOREIGN KEY (branch_id) REFERENCES branches(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS gift_vouchers(
    id INTEGER AUTO_INCREMENT PRIMARY KEY,
    request_key VARCHAR(80) NOT NULL UNIQUE,
    branch_id INTEGER NOT NULL,
    customer_id INTEGER NOT NULL,
    customer VARCHAR(255) NOT NULL,
    phone VARCHAR(80) NOT NULL DEFAULT '',
    code VARCHAR(64) NOT NULL UNIQUE,
    expires_on VARCHAR(10),
    amount INTEGER NOT NULL CHECK(amount > 0),
    method VARCHAR(32) NOT NULL CHECK(method IN ('tunai','qris','transfer','kartu')),
    tendered INTEGER NOT NULL CHECK(tendered >= amount),
    reference VARCHAR(255) NOT NULL DEFAULT '',
    cash_id INTEGER,
    created_by INTEGER NOT NULL,
    created_at VARCHAR(32) NOT NULL
,KEY gift_vouchers_branch_date(branch_id,created_at),KEY gift_vouchers_customer(customer_id),FOREIGN KEY (branch_id) REFERENCES branches(id),FOREIGN KEY (customer_id) REFERENCES customers(id),FOREIGN KEY (cash_id) REFERENCES cash(id),FOREIGN KEY (created_by) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS bookings(id INTEGER AUTO_INCREMENT PRIMARY KEY, request_key VARCHAR(80) UNIQUE NOT NULL, branch_id INTEGER NOT NULL, customer VARCHAR(255) NOT NULL, phone VARCHAR(80) NOT NULL DEFAULT '', service_id INTEGER, service_name VARCHAR(255) NOT NULL, duration INTEGER NOT NULL, price INTEGER NOT NULL, base_price INTEGER,addons_version INTEGER NOT NULL DEFAULT 1,addons LONGTEXT NOT NULL DEFAULT ('[]'),discount INTEGER NOT NULL DEFAULT 0, therapist_id INTEGER, room_id INTEGER, planned VARCHAR(32) NOT NULL, block_end VARCHAR(32) NOT NULL, room_end VARCHAR(32) NOT NULL, kind VARCHAR(32) NOT NULL, status VARCHAR(32) NOT NULL DEFAULT 'menunggu', actual_start VARCHAR(32), actual_end VARCHAR(32), cancellation_reason LONGTEXT, created_by INTEGER, created_at VARCHAR(32) NOT NULL,customer_id INTEGER,customer_arrived_at VARCHAR(32),wash_at VARCHAR(32),KEY bookings_customer(customer_id,planned),FOREIGN KEY (branch_id) REFERENCES branches(id),FOREIGN KEY (service_id) REFERENCES services(id),FOREIGN KEY (therapist_id) REFERENCES users(id),FOREIGN KEY (room_id) REFERENCES rooms(id),FOREIGN KEY (created_by) REFERENCES users(id),FOREIGN KEY (customer_id) REFERENCES customers(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS payments(id INTEGER AUTO_INCREMENT PRIMARY KEY, booking_id INTEGER NOT NULL UNIQUE, method VARCHAR(32) NOT NULL, amount INTEGER NOT NULL, tendered INTEGER NOT NULL, reference VARCHAR(255) NOT NULL DEFAULT '', cash_id INTEGER, created_by INTEGER, created_at VARCHAR(32) NOT NULL,FOREIGN KEY (booking_id) REFERENCES bookings(id),FOREIGN KEY (cash_id) REFERENCES cash(id),FOREIGN KEY (created_by) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS discounts(id INTEGER AUTO_INCREMENT PRIMARY KEY, booking_id INTEGER, amount INTEGER NOT NULL, reason LONGTEXT NOT NULL, state VARCHAR(32) NOT NULL DEFAULT 'menunggu', requested_by INTEGER, decided_by INTEGER, created_at VARCHAR(32) NOT NULL, decided_at VARCHAR(32),pending_booking_id INTEGER GENERATED ALWAYS AS (CASE WHEN state='menunggu' THEN booking_id ELSE NULL END) STORED,UNIQUE KEY one_pending_discount(pending_booking_id),FOREIGN KEY (booking_id) REFERENCES bookings(id),FOREIGN KEY (requested_by) REFERENCES users(id),FOREIGN KEY (decided_by) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS movements(id INTEGER AUTO_INCREMENT PRIMARY KEY,cash_id INTEGER,amount INTEGER NOT NULL,reason LONGTEXT NOT NULL,created_by INTEGER,created_at VARCHAR(32) NOT NULL,FOREIGN KEY (cash_id) REFERENCES cash(id),FOREIGN KEY (created_by) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS audit(id INTEGER AUTO_INCREMENT PRIMARY KEY,branch_id INTEGER,user_id INTEGER,action VARCHAR(255) NOT NULL,details LONGTEXT NOT NULL,created_at VARCHAR(32) NOT NULL,FOREIGN KEY (branch_id) REFERENCES branches(id),FOREIGN KEY (user_id) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS login_attempts("key" VARCHAR(255) PRIMARY KEY, count INTEGER NOT NULL, since DOUBLE PRECISION NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS ai_knowledge(id INTEGER AUTO_INCREMENT PRIMARY KEY,title VARCHAR(255) NOT NULL,body LONGTEXT NOT NULL,audience VARCHAR(16) NOT NULL,active INTEGER NOT NULL DEFAULT 1,updated_at VARCHAR(32) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS studio_drafts(id INTEGER AUTO_INCREMENT PRIMARY KEY,title VARCHAR(255) NOT NULL,brief LONGTEXT NOT NULL,platform VARCHAR(255) NOT NULL,duration INTEGER NOT NULL,tone VARCHAR(255) NOT NULL,goal LONGTEXT NOT NULL,sources LONGTEXT NOT NULL,script LONGTEXT NOT NULL DEFAULT (''),stage INTEGER NOT NULL DEFAULT 0,revision INTEGER NOT NULL DEFAULT 1,status VARCHAR(32) NOT NULL DEFAULT 'draft',outputs LONGTEXT NOT NULL DEFAULT ('[]'),created_by INTEGER NOT NULL,updated_at VARCHAR(32) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS integration_credentials(provider VARCHAR(64) PRIMARY KEY, encrypted LONGBLOB NOT NULL, suffix VARCHAR(8) NOT NULL, updated_at VARCHAR(32) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS hrd_rates(
    branch_id INTEGER NOT NULL,
    effective_from VARCHAR(10) NOT NULL,
    commission_basis_points INTEGER NOT NULL CHECK(commission_basis_points BETWEEN 0 AND 10000),
    daily_allowance INTEGER NOT NULL CHECK(daily_allowance >= 0),
    updated_by INTEGER NOT NULL,
    updated_at VARCHAR(32) NOT NULL,
    PRIMARY KEY(branch_id,effective_from)
,FOREIGN KEY (branch_id) REFERENCES branches(id),FOREIGN KEY (updated_by) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS hrd_violations(
    id INTEGER AUTO_INCREMENT PRIMARY KEY,
    request_key VARCHAR(80) NOT NULL UNIQUE,
    branch_id INTEGER NOT NULL,
    employee_id INTEGER NOT NULL,
    occurred_on VARCHAR(10) NOT NULL,
    description LONGTEXT NOT NULL,
    amount INTEGER NOT NULL CHECK(amount >= 0),
    created_by INTEGER NOT NULL,
    created_at VARCHAR(32) NOT NULL
,KEY hrd_violations_period(branch_id,occurred_on,employee_id),FOREIGN KEY (branch_id) REFERENCES branches(id),FOREIGN KEY (employee_id) REFERENCES users(id),FOREIGN KEY (created_by) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS hrd_therapist_commissions(
    user_id INTEGER NOT NULL,
    effective_from VARCHAR(10) NOT NULL,
    commission_basis_points INTEGER NOT NULL CHECK(commission_basis_points BETWEEN 0 AND 10000),
    updated_by INTEGER NOT NULL,
    updated_at VARCHAR(32) NOT NULL,
    PRIMARY KEY(user_id,effective_from)
,FOREIGN KEY (user_id) REFERENCES users(id),FOREIGN KEY (updated_by) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS customer_note_changes(
    id INTEGER AUTO_INCREMENT PRIMARY KEY,
    customer_id INTEGER NOT NULL,
    booking_id INTEGER,
    revision INTEGER NOT NULL CHECK(revision > 0),
    before_text LONGTEXT NOT NULL,
    after_text LONGTEXT NOT NULL,
    user_id INTEGER NOT NULL,
    actor_name VARCHAR(255) NOT NULL,
    created_at VARCHAR(32) NOT NULL
,profile_customer_id INTEGER GENERATED ALWAYS AS (CASE WHEN booking_id IS NULL THEN customer_id ELSE NULL END) STORED,UNIQUE KEY customer_profile_note_revision(profile_customer_id,revision),UNIQUE KEY customer_visit_note_revision(booking_id,revision),FOREIGN KEY (customer_id) REFERENCES customers(id),FOREIGN KEY (booking_id) REFERENCES bookings(id),FOREIGN KEY (user_id) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

INSERT INTO access_revision(id) VALUES(1) ON DUPLICATE KEY UPDATE id=id;
CREATE TRIGGER customer_notes_no_update BEFORE UPDATE ON customer_note_changes FOR EACH ROW SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT='Log catatan tidak dapat diubah atau dihapus';
CREATE TRIGGER customer_notes_no_delete BEFORE DELETE ON customer_note_changes FOR EACH ROW BEGIN IF NOT EXISTS(SELECT 1 FROM customers c JOIN branches b ON b.id=c.branch_id WHERE c.id=OLD.customer_id AND b.deleted_at LIKE 'purging:%') THEN SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT='Log catatan tidak dapat diubah atau dihapus'; END IF; END;

CREATE TABLE IF NOT EXISTS inventory_items(id INTEGER AUTO_INCREMENT PRIMARY KEY,branch_id INTEGER NOT NULL,name VARCHAR(160) NOT NULL,unit VARCHAR(32) NOT NULL,active INTEGER NOT NULL DEFAULT 1,version INTEGER NOT NULL DEFAULT 1,UNIQUE KEY inventory_item_name(branch_id,name),FOREIGN KEY(branch_id) REFERENCES branches(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS inventory_movements(id INTEGER AUTO_INCREMENT PRIMARY KEY,request_key VARCHAR(80) NOT NULL UNIQUE,payload_hash CHAR(64) NOT NULL,branch_id INTEGER NOT NULL,item_id INTEGER NOT NULL,direction VARCHAR(8) NOT NULL CHECK(direction IN ('in','out')),quantity_milli BIGINT NOT NULL CHECK(quantity_milli>0),day VARCHAR(10) NOT NULL,pic_id INTEGER NOT NULL,pic_name VARCHAR(160) NOT NULL,item_name VARCHAR(160) NOT NULL,unit VARCHAR(32) NOT NULL,note LONGTEXT NOT NULL,created_by INTEGER NOT NULL,created_at VARCHAR(32) NOT NULL,KEY inventory_branch_day(branch_id,day,id),KEY inventory_item_day(item_id,day,id),FOREIGN KEY(branch_id) REFERENCES branches(id),FOREIGN KEY(item_id) REFERENCES inventory_items(id),FOREIGN KEY(pic_id) REFERENCES users(id),FOREIGN KEY(created_by) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- WhatsApp inbox (Baileys)
CREATE TABLE IF NOT EXISTS whatsapp_accounts(id INTEGER AUTO_INCREMENT PRIMARY KEY,branch_id INTEGER NOT NULL UNIQUE,instance_key VARCHAR(64) NOT NULL UNIQUE,desired_state VARCHAR(16) NOT NULL DEFAULT 'stopped',connection_status VARCHAR(24) NOT NULL DEFAULT 'disconnected',epoch INTEGER NOT NULL DEFAULT 1,version INTEGER NOT NULL DEFAULT 1,account_phone VARCHAR(40),account_jid VARCHAR(191),display_name VARCHAR(255),qr_data MEDIUMTEXT,qr_expires_at VARCHAR(32),last_error VARCHAR(255),heartbeat_at VARCHAR(32),connected_at VARCHAR(32),last_message_at VARCHAR(32),messages_cleared_at VARCHAR(32),changed_by INTEGER,updated_at VARCHAR(32) NOT NULL,FOREIGN KEY(branch_id) REFERENCES branches(id),FOREIGN KEY(changed_by) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS whatsapp_auth(account_id INTEGER NOT NULL,category VARCHAR(64) NOT NULL,key_id VARCHAR(255) NOT NULL,value_data MEDIUMBLOB NOT NULL,PRIMARY KEY(account_id,category,key_id),FOREIGN KEY(account_id) REFERENCES whatsapp_accounts(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS whatsapp_contacts(account_id INTEGER NOT NULL,jid VARCHAR(191) NOT NULL,phone VARCHAR(40) NOT NULL DEFAULT '',display_name VARCHAR(255) NOT NULL DEFAULT '',updated_at VARCHAR(32) NOT NULL,PRIMARY KEY(account_id,jid),FOREIGN KEY(account_id) REFERENCES whatsapp_accounts(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS whatsapp_messages(id INTEGER AUTO_INCREMENT PRIMARY KEY,account_id INTEGER NOT NULL,branch_id INTEGER NOT NULL,chat_jid VARCHAR(191) NOT NULL,message_key VARCHAR(128) NOT NULL,direction VARCHAR(16) NOT NULL DEFAULT 'incoming',sender_jid VARCHAR(191) NOT NULL,sender_phone VARCHAR(40) NOT NULL DEFAULT '',sender_name VARCHAR(255) NOT NULL DEFAULT '',recipient_phone VARCHAR(40) NOT NULL DEFAULT '',chat_kind VARCHAR(16) NOT NULL,message_type VARCHAR(80) NOT NULL,body LONGTEXT NOT NULL,sent_at VARCHAR(32) NOT NULL,received_at VARCHAR(32) NOT NULL,source VARCHAR(16) NOT NULL,media_status VARCHAR(24) NOT NULL DEFAULT 'none',media_mime VARCHAR(160),media_name VARCHAR(255),media_bytes INTEGER,media_sha256 VARCHAR(64),media_attempts INTEGER NOT NULL DEFAULT 0,deleted_at VARCHAR(32),UNIQUE(account_id,chat_jid,message_key,sender_jid),FOREIGN KEY(account_id) REFERENCES whatsapp_accounts(id),FOREIGN KEY(branch_id) REFERENCES branches(id),KEY whatsapp_messages_branch(branch_id,id),KEY whatsapp_messages_phone(branch_id,sender_phone,id),KEY whatsapp_messages_chat(account_id,chat_jid,id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS whatsapp_message_parts(message_id INTEGER NOT NULL,kind VARCHAR(8) NOT NULL,part INTEGER NOT NULL,chunk_data BLOB NOT NULL,PRIMARY KEY(message_id,kind,part),FOREIGN KEY(message_id) REFERENCES whatsapp_messages(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
