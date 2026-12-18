-- =====================================================================
-- ระบบบริหารจัดการครุภัณฑ์ (parcel2) — โครงสร้างฐานข้อมูล PostgreSQL / Neon
-- รันครั้งเดียวบนฐานข้อมูลว่าง (ระบบจะรันให้อัตโนมัติเมื่อเชื่อมต่อครั้งแรก)
-- =====================================================================

CREATE OR REPLACE FUNCTION set_updated_at() RETURNS trigger AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TABLE IF NOT EXISTS users (
    id SERIAL PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    full_name VARCHAR(150) NOT NULL,
    email VARCHAR(100),
    phone VARCHAR(20),
    department VARCHAR(100),
    position VARCHAR(100),
    position_level VARCHAR(100),
    role VARCHAR(20) NOT NULL DEFAULT 'user' CHECK (role IN ('admin','supply_officer','department_head','director','user')),
    avatar VARCHAR(255),
    status SMALLINT NOT NULL DEFAULT 1,
    telegram_chat_id VARCHAR(64),
    telegram_notify_service SMALLINT DEFAULT 1,
    telegram_notify_committee SMALLINT DEFAULT 1,
    telegram_notify_transfer SMALLINT DEFAULT 1,
    created_at TIMESTAMP DEFAULT NOW(),
    updated_at TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS asset_categories (
    id SERIAL PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    description TEXT,
    created_at TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS assets (
    id SERIAL PRIMARY KEY,
    asset_code VARCHAR(50) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL,
    description TEXT,
    category_id INT REFERENCES asset_categories(id) ON DELETE SET NULL,
    serial_number VARCHAR(100),
    brand VARCHAR(100),
    model VARCHAR(100),
    purchase_date DATE,
    purchase_price NUMERIC(12,2) DEFAULT 0,
    warranty_expire DATE,
    location VARCHAR(255),
    building VARCHAR(100),
    floor VARCHAR(10),
    room VARCHAR(50),
    holder_id INT REFERENCES users(id) ON DELETE SET NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active' CHECK (status IN ('active','damaged','lost','retired','transferred')),
    qr_code VARCHAR(255),
    image VARCHAR(255),
    notes TEXT,
    created_at TIMESTAMP DEFAULT NOW(),
    updated_at TIMESTAMP DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_assets_category ON assets(category_id);
CREATE INDEX IF NOT EXISTS idx_assets_holder ON assets(holder_id);
CREATE INDEX IF NOT EXISTS idx_assets_location ON assets(location);

CREATE TABLE IF NOT EXISTS activity_logs (
    id SERIAL PRIMARY KEY,
    user_id INT REFERENCES users(id) ON DELETE SET NULL,
    action VARCHAR(100) NOT NULL,
    description TEXT,
    ip_address VARCHAR(45),
    created_at TIMESTAMP DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_logs_user ON activity_logs(user_id);

CREATE TABLE IF NOT EXISTS notifications (
    id SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    title VARCHAR(255) NOT NULL,
    message TEXT NOT NULL,
    link VARCHAR(255),
    type VARCHAR(10) NOT NULL DEFAULT 'info',
    is_read SMALLINT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_notifications_user ON notifications(user_id, is_read);

CREATE TABLE IF NOT EXISTS authen_font_name (id SERIAL PRIMARY KEY, font_name VARCHAR(255) NOT NULL DEFAULT '');
CREATE TABLE IF NOT EXISTS authen_l_position (id SERIAL PRIMARY KEY, level_position VARCHAR(255) NOT NULL);
CREATE TABLE IF NOT EXISTS authen_part (id SERIAL PRIMARY KEY, part_name VARCHAR(255) NOT NULL, use_part CHAR(1));
CREATE TABLE IF NOT EXISTS authen_position (id SERIAL PRIMARY KEY, position VARCHAR(255) NOT NULL, use_position CHAR(1));
CREATE TABLE IF NOT EXISTS type_volume (id SERIAL PRIMARY KEY, type_volume VARCHAR(255) NOT NULL);

CREATE TABLE IF NOT EXISTS committee_orders (
    id SERIAL PRIMARY KEY,
    fiscal_year INT NOT NULL,
    order_number VARCHAR(100),
    order_date DATE,
    pdf_file VARCHAR(255),
    meeting_report_file VARCHAR(255),
    meeting_report_uploaded_at TIMESTAMP,
    meeting_report_uploaded_by INT REFERENCES users(id) ON DELETE SET NULL,
    description TEXT,
    status VARCHAR(10) NOT NULL DEFAULT 'active',
    created_by INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    created_at TIMESTAMP DEFAULT NOW(),
    updated_at TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS committee_members (
    id SERIAL PRIMARY KEY,
    order_id INT NOT NULL REFERENCES committee_orders(id) ON DELETE CASCADE,
    user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    role VARCHAR(10) NOT NULL DEFAULT 'member',
    created_at TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS inspection_projects (
    id SERIAL PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    fiscal_year INT NOT NULL,
    committee_order_id INT REFERENCES committee_orders(id) ON DELETE SET NULL,
    start_date DATE,
    end_date DATE,
    status VARCHAR(15) NOT NULL DEFAULT 'draft',
    summary TEXT,
    created_by INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    created_at TIMESTAMP DEFAULT NOW(),
    updated_at TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS inspection_groups (
    id SERIAL PRIMARY KEY,
    project_id INT NOT NULL REFERENCES inspection_projects(id) ON DELETE CASCADE,
    name VARCHAR(255) NOT NULL,
    description TEXT,
    created_at TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS inspection_group_members (
    id SERIAL PRIMARY KEY,
    group_id INT NOT NULL REFERENCES inspection_groups(id) ON DELETE CASCADE,
    user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    created_at TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS inspection_items (
    id SERIAL PRIMARY KEY,
    project_id INT NOT NULL REFERENCES inspection_projects(id) ON DELETE CASCADE,
    asset_id INT NOT NULL REFERENCES assets(id) ON DELETE CASCADE,
    group_id INT REFERENCES inspection_groups(id) ON DELETE SET NULL,
    assigned_to INT REFERENCES users(id) ON DELETE SET NULL,
    status VARCHAR(15) NOT NULL DEFAULT 'pending',
    note TEXT,
    photo VARCHAR(255),
    inspected_at TIMESTAMP,
    inspected_by INT REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP DEFAULT NOW(),
    updated_at TIMESTAMP DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_items_project ON inspection_items(project_id, status);
CREATE INDEX IF NOT EXISTS idx_items_asset ON inspection_items(asset_id);

CREATE TABLE IF NOT EXISTS inspection_reports (
    id SERIAL PRIMARY KEY,
    project_id INT NOT NULL REFERENCES inspection_projects(id) ON DELETE CASCADE,
    user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    file_path VARCHAR(255) NOT NULL,
    comment TEXT,
    created_at TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS procurements (
    id SERIAL PRIMARY KEY,
    type VARCHAR(10) NOT NULL CHECK (type IN ('repair','credit','cash')),
    fiscal_year VARCHAR(4) NOT NULL,
    doc_no VARCHAR(50) NOT NULL,
    doc_date DATE NOT NULL,
    subject VARCHAR(255),
    requester_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    repair_reason TEXT,
    repair_detail TEXT,
    buy_reason TEXT,
    receipt_no VARCHAR(50),
    vendor_name VARCHAR(255),
    delivery_date DATE,
    total_amount NUMERIC(15,2) DEFAULT 0,
    inspector_id INT,
    supply_officer_id INT,
    director_id INT,
    head_officer_id INT,
    status VARCHAR(10) DEFAULT 'draft',
    spec_detail TEXT,
    budget_source VARCHAR(255),
    reference_price NUMERIC(15,2),
    reference_source VARCHAR(255),
    due_date DATE,
    warranty VARCHAR(255),
    penalty_rate VARCHAR(100),
    vendor_address TEXT,
    vendor_tax_id VARCHAR(20),
    vendor_phone VARCHAR(50),
    po_no VARCHAR(50),
    po_date DATE,
    approve_date DATE,
    invoice_date DATE,
    inspect_date DATE,
    inspector2_id INT,
    inspector3_id INT,
    chief_id INT,
    is_sme SMALLINT DEFAULT 0,
    is_local_made SMALLINT DEFAULT 1,
    created_at TIMESTAMP DEFAULT NOW(),
    updated_at TIMESTAMP DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_proc_requester ON procurements(requester_id);

CREATE TABLE IF NOT EXISTS procurement_items (
    id SERIAL PRIMARY KEY,
    procurement_id INT NOT NULL REFERENCES procurements(id) ON DELETE CASCADE,
    asset_id INT REFERENCES assets(id) ON DELETE SET NULL,
    item_name VARCHAR(255) NOT NULL,
    quantity INT DEFAULT 1,
    unit VARCHAR(50),
    spec TEXT,
    unit_price NUMERIC(15,2) DEFAULT 0,
    total_price NUMERIC(15,2) DEFAULT 0,
    created_at TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS service_requests (
    id SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    request_type VARCHAR(10) NOT NULL CHECK (request_type IN ('repair','purchase')),
    asset_id INT,
    asset_name VARCHAR(255),
    asset_description TEXT,
    details TEXT,
    asset_volume INT,
    type_asset INT,
    details_buy TEXT,
    status VARCHAR(50) DEFAULT 'pending',
    admin_note TEXT,
    result_images TEXT,
    reporter_name VARCHAR(255),
    file_path VARCHAR(255),
    created_at TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS system_settings (
    id INT PRIMARY KEY DEFAULT 1,
    org_name VARCHAR(255) DEFAULT 'ระบบบริหารจัดการครุภัณฑ์',
    org_name_en VARCHAR(255) DEFAULT 'Asset Management System',
    agency_name VARCHAR(255) DEFAULT 'ชื่อหน่วยงานของคุณ',
    theme_color VARCHAR(50) DEFAULT 'blue',
    logo_path VARCHAR(255),
    telegram_bot_token VARCHAR(255),
    telegram_bot_username VARCHAR(100),
    telegram_enabled SMALLINT DEFAULT 0,
    telegram_admin_chat_ids TEXT,
    doc_font VARCHAR(50),
    doc_unit VARCHAR(255),
    finance_unit VARCHAR(255),
    agency_address TEXT,
    agency_phone VARCHAR(100),
    doc_prefix VARCHAR(50),
    approver_title VARCHAR(255),
    chief_title VARCHAR(255),
    delegation_text TEXT,
    budget_default VARCHAR(255),
    updated_at TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS transfer_requests (
    id SERIAL PRIMARY KEY,
    asset_id INT NOT NULL REFERENCES assets(id) ON DELETE CASCADE,
    from_user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    to_user_id INT REFERENCES users(id) ON DELETE SET NULL,
    transfer_type VARCHAR(10) NOT NULL,
    reason TEXT,
    status VARCHAR(10) NOT NULL DEFAULT 'pending',
    approved_by INT REFERENCES users(id) ON DELETE SET NULL,
    approved_at TIMESTAMP,
    notes TEXT,
    created_at TIMESTAMP DEFAULT NOW(),
    updated_at TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS login_attempts (
    id SERIAL PRIMARY KEY,
    username VARCHAR(100) NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    success SMALLINT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_login_user ON login_attempts(username, created_at);
CREATE INDEX IF NOT EXISTS idx_login_ip ON login_attempts(ip_address, created_at);

CREATE TABLE IF NOT EXISTS app_meta (k VARCHAR(50) PRIMARY KEY, v TEXT);

-- ปรับ updated_at อัตโนมัติ (แทน ON UPDATE CURRENT_TIMESTAMP ของ MySQL)
DO $$
DECLARE t TEXT;
BEGIN
    FOREACH t IN ARRAY ARRAY['users','assets','committee_orders','inspection_projects','inspection_items','procurements','service_requests','system_settings','transfer_requests']
    LOOP
        EXECUTE format('DROP TRIGGER IF EXISTS trg_%s_updated ON %I', t, t);
        EXECUTE format('CREATE TRIGGER trg_%s_updated BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION set_updated_at()', t, t);
    END LOOP;
END $$;

INSERT INTO system_settings (id) VALUES (1) ON CONFLICT (id) DO NOTHING;
