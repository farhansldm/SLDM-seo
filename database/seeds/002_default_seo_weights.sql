SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- Seed default industry SEO scoring weights for the initial company workspace.
INSERT IGNORE INTO seo_scoring_weights (
    id, workspace_id, industry_tag,
    weight_ref_domains, weight_domain_rank, weight_exact_title, weight_homepage,
    weight_content_length, weight_entity_coverage, weight_schema_presence,
    spearman_rho, sample_size, calibrated_at, updated_at
) VALUES
(
    '00000000-0000-4000-8000-000000000201',
    '00000000-0000-4000-8000-000000000001',
    'general',
    0.4500, 0.2500, 0.1500, 0.1500,
    0.2000, 0.2500, 0.1500,
    NULL, 0, NULL, UTC_TIMESTAMP()
),
(
    '00000000-0000-4000-8000-000000000202',
    '00000000-0000-4000-8000-000000000001',
    'saas',
    0.4200, 0.2800, 0.1800, 0.1200,
    0.2200, 0.2800, 0.1400,
    NULL, 0, NULL, UTC_TIMESTAMP()
),
(
    '00000000-0000-4000-8000-000000000203',
    '00000000-0000-4000-8000-000000000001',
    'ecommerce',
    0.4000, 0.2500, 0.2000, 0.1500,
    0.1500, 0.2200, 0.2500,
    NULL, 0, NULL, UTC_TIMESTAMP()
),
(
    '00000000-0000-4000-8000-000000000204',
    '00000000-0000-4000-8000-000000000001',
    'local_service',
    0.3500, 0.2000, 0.2500, 0.2000,
    0.1800, 0.2400, 0.2200,
    NULL, 0, NULL, UTC_TIMESTAMP()
),
(
    '00000000-0000-4000-8000-000000000205',
    '00000000-0000-4000-8000-000000000001',
    'healthcare',
    0.4500, 0.3200, 0.1300, 0.1000,
    0.2500, 0.3000, 0.2000,
    NULL, 0, NULL, UTC_TIMESTAMP()
),
(
    '00000000-0000-4000-8000-000000000206',
    '00000000-0000-4000-8000-000000000001',
    'finance',
    0.4600, 0.3400, 0.1200, 0.0800,
    0.2500, 0.3000, 0.2000,
    NULL, 0, NULL, UTC_TIMESTAMP()
);
