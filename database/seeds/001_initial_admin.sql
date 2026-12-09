SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- Seed default agency workspace and initial administrator account.
-- Initial login credentials: admin@sldm.com / Admin@123456 (change immediately after first login).

INSERT IGNORE INTO workspaces (id, name, default_country_code, default_location_code, created_at)
VALUES (
    '00000000-0000-4000-8000-000000000001',
    'SLDM SEO Agency',
    'AU',
    2036,
    UTC_TIMESTAMP()
);

INSERT IGNORE INTO users (id, email, password_hash, full_name, is_active, last_login_at, created_at)
VALUES (
    '00000000-0000-4000-8000-000000000010',
    'admin@sldm.com',
    '$2y$12$0LSBiZuvnP6rxYS9cIVj.OmV6QZAyj0J5NsOX/m0q/mVkDQ4y81Li',
    'SLDM Admin',
    1,
    NULL,
    UTC_TIMESTAMP()
);

INSERT IGNORE INTO workspace_members (workspace_id, user_id, role, created_at)
VALUES (
    '00000000-0000-4000-8000-000000000001',
    '00000000-0000-4000-8000-000000000010',
    'admin',
    UTC_TIMESTAMP()
);

INSERT IGNORE INTO projects (
    id,
    workspace_id,
    domain,
    name,
    industry_tag,
    cms,
    business_category,
    primary_country,
    preferred_locale,
    target_location_code,
    target_language_code,
    target_locations_json,
    target_search_engines_json,
    status,
    share_token,
    created_at
)
VALUES (
    '00000000-0000-4000-8000-000000000101',
    '00000000-0000-4000-8000-000000000001',
    'rrcw.com.au',
    'RR Car Wash Parramatta',
    'automotive_detailing',
    'Custom',
    'Car Wash & Detailing',
    'Australia',
    'en-AU',
    2036,
    'en',
    JSON_ARRAY('Parramatta NSW 2150', 'Sydney NSW'),
    JSON_ARRAY('google'),
    'active',
    'sldmdefaultsharetoken00000000001',
    UTC_TIMESTAMP()
);
