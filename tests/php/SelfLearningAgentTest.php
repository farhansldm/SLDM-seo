<?php

declare(strict_types=1);

namespace Tests;

use App\Core\AppFactory;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\LearningAgent\EmbeddingClient;
use App\LearningAgent\LearningTrainer;
use App\LearningAgent\PreFlightCritic;
use App\LearningAgent\RuleRetriever;
use App\LearningAgent\WeightCalibrator;
use PDO;
use PHPUnit\Framework\TestCase;

final class SelfLearningAgentTest extends TestCase
{
    private PDO $pdo;
    private Router $router;

    private string $wsAId = '11111111-1111-4111-8111-1111111111a1';
    private string $wsBId = '22222222-2222-4222-8222-2222222222b2';
    private string $adminAId = '33333333-3333-4333-8333-3333333333a1';
    private string $leadAId = '33333333-3333-4333-8333-3333333333a2';
    private string $analystAId = '33333333-3333-4333-8333-3333333333a3';
    private string $adminBId = '44444444-4444-4444-8444-4444444444b2';
    private string $projAId = '55555555-5555-4555-8555-5555555555a1';

    /** @var callable|null */
    private $llmTransport = null;

    /** @var callable|null */
    private $embeddingTransport = null;

    protected function setUp(): void
    {
        $this->pdo = Database::connect([
            'driver' => 'sqlite',
            'path' => ':memory:',
        ]);
        $this->createSchema($this->pdo);
        $this->seedData();

        $this->embeddingTransport = static function (string $provider, string $url, array $headers, array $payload): array {
            $text = (string) ($payload['content']['parts'][0]['text'] ?? $payload['input'] ?? '');
            $lower = strtolower($text);
            if (str_contains($lower, 'ceramic') || str_contains($lower, 'coating')) {
                $vector = [0.95, 0.20, 0.10, 0.05];
            } elseif (str_contains($lower, 'schema') || str_contains($lower, 'json-ld')) {
                $vector = [0.10, 0.95, 0.10, 0.05];
            } else {
                $vector = [0.25, 0.25, 0.85, 0.15];
            }
            if ($provider === 'openai') {
                return ['data' => [['embedding' => $vector]]];
            }
            return ['embedding' => ['values' => $vector]];
        };

        $this->llmTransport = null;
        $this->router = $this->buildRouter();
    }

    public function testPreFlightCriticCatchesHallucinationsAndSelfRepairPassesOnSecondAttempt(): void
    {
        $critic = new PreFlightCritic();
        $serpContext = [
            'primaryKeyword' => 'ceramic coating parramatta',
            'keywordMetrics' => [
                'searchVolume' => 1200,
                'kdScore' => 42,
            ],
            'targetDom' => [
                'url' => 'https://rrcw.com.au/ceramic-coating',
                'statusCode' => 200,
                'wordCount' => 750,
                'h1' => '',
                'isClientRendered' => true,
                'canonicalUrl' => 'https://rrcw.com.au/ceramic-coating',
                'canonicalStatus' => 'self',
                'schemaTypes' => ['Service'],
            ],
            'serpGap' => [
                'dominantPageFormat' => 'service_landing_page',
                'mustCoverEntities' => ['paint correction', 'hydrophobic protection', 'graphene warranty'],
            ],
        ];

        $badDraft = [
            'title' => 'Short',
            'metaDescription' => 'Too short',
            'proposedFormat' => 'blog_listicle',
            'h1' => 'Ceramic Coating',
            'bodyCopy' => 'ceramic coating parramatta ceramic coating parramatta ceramic coating parramatta thin advice.',
            'citedMetrics' => [
                'searchVolume' => 99999,
                'kdScore' => 42,
            ],
            'domClaims' => ['missing_h1', 'thin_content'],
            'jsonLd' => '{broken json-ld',
            'recommendations' => ['Fix missing H1 on this SPA because search volume 99999 warrants changes'],
        ];

        $badReport = $critic->validate($serpContext, $badDraft);
        $this->assertFalse($badReport['passed']);
        $this->assertLessThan(90, $badReport['score']);
        $failedGates = array_column($badReport['failures'], 'gate');
        $this->assertContains('pixel_widths', $failedGates);
        $this->assertContains('zero_hallucination', $failedGates);
        $this->assertContains('format_alignment', $failedGates);
        $this->assertContains('entities_and_density', $failedGates);
        $this->assertContains('json_ld_schema', $failedGates);

        $goodDraft = [
            'title' => 'Ceramic Coating Parramatta | 9H Paint Protection & Warranty',
            'metaDescription' => 'Protect your vehicle with professional ceramic coating in Parramatta, including paint correction, hydrophobic protection, and a graphene warranty.',
            'proposedFormat' => 'service_landing_page',
            'h1' => 'Ceramic Coating Parramatta Specialists',
            'outline' => ['Benefits of Paint Correction', 'Hydrophobic Protection Tiers', 'Graphene Warranty Coverage'],
            'bodyCopy' => implode(' ', [
                'Professional detailing studios prepare clear coats carefully before applying multi-layer quartz protection across urban Australian roads.',
                'Our process begins with thorough paint correction to eliminate swirl marks and oxidation prior to bonding.',
                'Drivers gain long-lasting hydrophobic protection that repels road grime, bird droppings, and harsh UV radiation year-round.',
                'Every studio package includes documented maintenance schedules and a comprehensive graphene warranty for complete ownership peace of mind.',
                'Customers searching for ceramic coating parramatta receive certified thickness inspections, cured infrared finishes, and transparent aftercare guidance.',
                'Technicians inspect panel gloss readings, decontaminate iron deposits, polish high-wear bumpers, and verify water beading angles before handover.',
                'Scheduled annual top-up washes preserve slick surface tension, resist brake dust staining, and maintain showroom clarity across Sydney seasons.',
            ]),
            'citedMetrics' => [
                'searchVolume' => 1200,
                'kdScore' => 42,
            ],
            'domClaims' => [],
            'jsonLd' => [
                '@context' => 'https://schema.org',
                '@type' => 'Service',
                'name' => 'Ceramic Coating Parramatta',
                'areaServed' => 'Parramatta NSW',
            ],
            'recommendations' => [
                'Expand paint correction process details and warranty terms on the service landing page.',
            ],
        ];

        $goodReport = $critic->validate($serpContext, $goodDraft);
        $this->assertTrue($goodReport['passed']);
        $this->assertSame(100, $goodReport['score']);

        // Verify strengthened critic catches internal name leak, meta/JSON-LD mismatch, ellipsis, and wrong URL host
        $leakyCtx = $serpContext + [
            'publicDomain' => 'rrcw.com.au',
            'targetUrl' => 'https://rrcw.com.au/ceramic-coating',
            'internalNames' => ['Secret Internal Agency Account'],
        ];
        $leakyDraft = $goodDraft;
        $leakyDraft['metaDescription'] = 'Complete ceramic coating for Secret Internal Agency Account with 9H protection and warranty...';
        $leakyDraft['jsonLd'] = [
            '@context' => 'https://schema.org',
            '@type' => 'Service',
            'name' => 'Ceramic Coating',
            'description' => 'Different mismatched description.',
            'url' => 'https://wrong-domain.example/ceramic-coating',
        ];
        $leakyReport = $critic->validate($leakyCtx, $leakyDraft);
        $this->assertFalse($leakyReport['passed']);
        $leakyMessages = implode(' | ', array_column($leakyReport['failures'], 'message'));
        $this->assertStringContainsString('Internal client/project name', $leakyMessages);
        $this->assertStringContainsString('truncated with ellipsis', $leakyMessages);
        $this->assertStringContainsString('jsonLd.description must match metaDescription', $leakyMessages);
        $this->assertStringContainsString('does not match verified target URL host', $leakyMessages);

        $llmCalls = 0;
        $capturedFailures = [];
        $this->llmTransport = static function (string $prompt, int $attempt, array $failures) use (&$llmCalls, &$capturedFailures, $badDraft, $goodDraft): array {
            $llmCalls++;
            if ($attempt === 0) {
                return $badDraft;
            }
            $capturedFailures = $failures;
            return $goodDraft;
        };
        $this->router = $this->buildRouter();

        $token = $this->loginToken('analyst-a@sldm.com', 'AnalystPass123!');
        $res = $this->dispatch('POST', '/agent/generate', [
            'projectId' => $this->projAId,
            'taskType' => 'content_brief',
            'primaryKeyword' => 'ceramic coating parramatta',
            'targetUrl' => 'https://rrcw.com.au/ceramic-coating',
            'industryTag' => 'automotive',
            'instructions' => 'Create an authoritative local service brief.',
            'serpContext' => $serpContext,
        ], ['authorization' => 'Bearer ' . $token]);

        $this->assertSame(201, $res->status());
        $ep = $res->payload()['data']['episode'];
        $this->assertSame(2, $llmCalls);
        $this->assertNotEmpty($capturedFailures);
        $this->assertSame(1, $ep['repairAttempts']);
        $this->assertSame(100, $ep['criticScore']);
        $this->assertTrue($ep['criticPassed']);

        $persisted = $this->pdo->query("SELECT critic_score, repair_attempts FROM agent_episodes WHERE id = '{$ep['id']}'")->fetch();
        $this->assertIsArray($persisted);
        $this->assertSame(100, (int) $persisted['critic_score']);
        $this->assertSame(1, (int) $persisted['repair_attempts']);
    }

    public function testRuleRetrieverBinaryFloat32CosineRankingGoldenEpisodesAndFallback(): void
    {
        $embeddings = new EmbeddingClient('gemini', '', 'text-embedding-004', 20, $this->embeddingTransport);
        $vecA = [0.95, 0.20, 0.10, 0.05];
        $vecB = [0.05, 0.98, 0.10, 0.05];
        $this->assertEqualsWithDelta(1.0, $embeddings->cosineSimilarity($vecA, $embeddings->unpackVector($embeddings->packVector($vecA))), 0.0001);

        $now = gmdate('Y-m-d H:i:s');
        // Matching industry rule (high similarity + weight)
        $r1Id = 'aaaa1111-1111-4111-8111-111111111111';
        // Orthogonal industry rule
        $r2Id = 'aaaa2222-2222-4222-8222-222222222222';
        // Global rule pending lead review (must be excluded)
        $r3Id = 'aaaa3333-3333-4333-8333-333333333333';
        // Low-confidence active rule (< 0.500, must be excluded)
        $r4Id = 'aaaa4444-4444-4444-8444-444444444444';
        // Dimension-mismatched rule (2 dims vs 4 dims -> triggers Jaccard fallback safely)
        $r5Id = 'aaaa5555-5555-4555-8555-555555555555';

        $insRule = $this->pdo->prepare(
            'INSERT INTO agent_learned_rules (id, workspace_id, task_type, industry_tag, rule_title, rule_text, embedding_blob, embedding_dims, confidence_weight, approval_status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insRule->execute([$r1Id, $this->wsAId, 'content_brief', 'automotive', 'Include Paint Protection Warranty', 'Mention ceramic warranty clearly.', $embeddings->packVector($vecA), 4, 2.000, 'active', $now]);
        $insRule->execute([$r2Id, $this->wsAId, 'content_brief', 'automotive', 'Add Unrelated Tax Tables', 'Schema note for taxes.', $embeddings->packVector($vecB), 4, 2.500, 'active', $now]);
        $insRule->execute([$r3Id, $this->wsAId, 'content_brief', '*', 'Pending Global Rule', 'Pending approval.', $embeddings->packVector($vecA), 4, 4.000, 'pending_lead_review', $now]);
        $insRule->execute([$r4Id, $this->wsAId, 'content_brief', 'automotive', 'Decayed Rule', 'Low weight.', $embeddings->packVector($vecA), 4, 0.420, 'active', $now]);
        $insRule->execute([$r5Id, $this->wsAId, 'content_brief', '*', 'Ceramic Coating Fallback Rule', 'Verify ceramic coating query dimensions.', $embeddings->packVector([0.9, 0.1]), 2, 1.200, 'active', $now]);

        // Seed 3 episodes (2 golden >= 7.0, 1 non-golden 5.5)
        $insEp = $this->pdo->prepare(
            "INSERT INTO agent_episodes (id, workspace_id, project_id, task_type, primary_keyword, industry_tag, serp_context_json, prompt_hash, agent_output_json, critic_score, critic_passed, critic_report_json, reward_score, model_used, created_at)
             VALUES (?, ?, ?, 'content_brief', ?, 'automotive', '{}', ?, ?, 98, 1, '{}', ?, 'gemini-4-hydrogen', ?)"
        );
        $insEp->execute(['bbbb1111-1111-4111-8111-111111111111', $this->wsAId, $this->projAId, 'ceramic coating sydney', hash('sha256', '1'), json_encode(['title' => 'Top Golden']), 9.20, $now]);
        $insEp->execute(['bbbb2222-2222-4222-8222-222222222222', $this->wsAId, $this->projAId, 'paint protection sydney', hash('sha256', '2'), json_encode(['title' => 'Second Golden']), 7.50, $now]);
        $insEp->execute(['bbbb3333-3333-4333-8333-333333333333', $this->wsAId, $this->projAId, 'car polish', hash('sha256', '3'), json_encode(['title' => 'Below Threshold']), 5.50, $now]);

        $retriever = new RuleRetriever($this->pdo, $embeddings);
        $ctx = $retriever->retrieveContext($this->wsAId, 'content_brief', 'automotive', 'ceramic coating parramatta');

        $ruleIds = array_column($ctx['rules'], 'id');
        $this->assertSame($r1Id, $ruleIds[0]);
        $this->assertSame('vector_cosine', $ctx['rules'][0]['matchMode']);
        $this->assertNotContains($r3Id, $ruleIds);
        $this->assertNotContains($r4Id, $ruleIds);
        $this->assertContains($r5Id, $ruleIds);

        $fallbackRule = array_values(array_filter($ctx['rules'], static fn (array $r): bool => $r['id'] === $r5Id))[0];
        $this->assertSame('lexical_fallback', $fallbackRule['matchMode']);

        $this->assertCount(2, $ctx['goldenEpisodes']);
        $this->assertSame('bbbb1111-1111-4111-8111-111111111111', $ctx['goldenEpisodes'][0]['id']);
    }

    public function testLearningTrainerDeduplicatesSimilarRulesQueuesGlobalModerationAndEnforcesRbac(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $ep1 = 'cccc1111-1111-4111-8111-111111111111';
        $ep2 = 'cccc2222-2222-4222-8222-222222222222';
        $ep3 = 'cccc3333-3333-4333-8333-333333333333';

        foreach ([$ep1, $ep2, $ep3] as $idx => $id) {
            $this->pdo->prepare(
                "INSERT INTO agent_episodes (id, workspace_id, project_id, task_type, primary_keyword, industry_tag, serp_context_json, prompt_hash, agent_output_json, critic_score, critic_passed, critic_report_json, model_used, created_at)
                 VALUES (?, ?, ?, 'content_brief', ?, 'automotive', '{}', ?, ?, 90, 1, '{}', 'gemini-4-hydrogen', ?)"
            )->execute([$id, $this->wsAId, $this->projAId, "kw {$idx}", hash('sha256', $id), json_encode(['title' => "Old Title {$idx}"]), $now]);
        }

        $analystToken = $this->loginToken('analyst-a@sldm.com', 'AnalystPass123!');
        $leadToken = $this->loginToken('lead-a@sldm.com', 'LeadPass123!');
        $otherAdminToken = $this->loginToken('admin-b@other.com', 'OtherPass123!');

        // Submit 2 similar edits + 1 rejection (global scope rule)
        $r1 = $this->dispatch('POST', "/agent/episodes/{$ep1}/feedback", [
            'action' => 'edited',
            'reasonCode' => 'tone_too_generic',
            'correctedOutput' => ['title' => 'Ceramic Coating Parramatta | 9H Protection'],
        ], ['authorization' => 'Bearer ' . $analystToken]);
        $this->assertSame(201, $r1->status());

        $r2 = $this->dispatch('POST', "/agent/episodes/{$ep2}/feedback", [
            'action' => 'edited',
            'reasonCode' => 'tone_too_generic',
            'correctedOutput' => ['title' => 'Ceramic Coating Sydney | 9H Protection'],
        ], ['authorization' => 'Bearer ' . $analystToken]);
        $this->assertSame(201, $r2->status());

        $r3 = $this->dispatch('POST', "/agent/episodes/{$ep3}/feedback", [
            'action' => 'rejected',
            'reasonCode' => 'fabricated_schema',
            'reviewerNotes' => 'Never invent aggregateRating in schema.',
        ], ['authorization' => 'Bearer ' . $analystToken]);
        $this->assertSame(201, $r3->status());

        $distillStep = 0;
        $distiller = static function (array $ctx) use (&$distillStep): array {
            $distillStep++;
            if ($distillStep <= 2) {
                return [
                    'ruleTitle' => 'Include Location & Coating Hardness in Title',
                    'ruleText' => 'Ceramic coating titles must mention city name and 9H ceramic specification.',
                    'badSnippet' => 'Old Title',
                    'goodSnippet' => 'Ceramic Coating Parramatta | 9H Protection',
                    'scope' => 'industry',
                ];
            }
            return [
                'ruleTitle' => 'Never Fabricate Schema AggregateRating',
                'ruleText' => 'Always verify JSON-LD ratings against real reviews before emitting schema.',
                'badSnippet' => '{"aggregateRating": 5}',
                'goodSnippet' => '{"@type": "Service"}',
                'scope' => 'global',
            ];
        };

        $embeddings = new EmbeddingClient('gemini', '', 'text-embedding-004', 20, $this->embeddingTransport);
        $trainer = new LearningTrainer($this->pdo, $embeddings, 'gemini', '', 'gemini-4-hydrogen', $distiller);
        $summary = $trainer->processPendingFeedback(50);

        $this->assertSame(3, $summary['processed']);
        $this->assertSame(2, $summary['createdRules']);
        $this->assertSame(1, $summary['deduplicatedBoosts']);
        $this->assertSame(1, $summary['pendingLeadReview']);

        $industryRules = $this->dispatch('GET', '/agent/rules?status=active', [], ['authorization' => 'Bearer ' . $analystToken]);
        $this->assertSame(200, $industryRules->status());
        $this->assertCount(1, $industryRules->payload()['data']['rules']);
        $this->assertEqualsWithDelta(1.250, $industryRules->payload()['data']['rules'][0]['confidenceWeight'], 0.001);

        $pendingRules = $this->dispatch('GET', '/agent/rules?status=pending_lead_review', [], ['authorization' => 'Bearer ' . $analystToken]);
        $this->assertCount(1, $pendingRules->payload()['data']['rules']);
        $globalRuleId = $pendingRules->payload()['data']['rules'][0]['id'];
        $this->assertSame('*', $pendingRules->payload()['data']['rules'][0]['industryTag']);

        // Analyst cannot moderate global rules (403)
        $forbidden = $this->dispatch('PATCH', "/agent/rules/{$globalRuleId}", ['approvalStatus' => 'active'], ['authorization' => 'Bearer ' . $analystToken]);
        $this->assertSame(403, $forbidden->status());

        // Cross-workspace admin cannot access Workspace A's rule (404)
        $crossTenant = $this->dispatch('PATCH', "/agent/rules/{$globalRuleId}", ['approvalStatus' => 'active'], ['authorization' => 'Bearer ' . $otherAdminToken]);
        $this->assertSame(404, $crossTenant->status());

        // SEO Lead approves global rule cleanly (200)
        $approved = $this->dispatch('PATCH', "/agent/rules/{$globalRuleId}", ['approvalStatus' => 'active'], ['authorization' => 'Bearer ' . $leadToken]);
        $this->assertSame(200, $approved->status());
        $this->assertSame('active', $approved->payload()['data']['approvalStatus']);
    }

    public function testWeightCalibratorReinforcementArchivingSpearmanAndAnalytics(): void
    {
        $now = time();
        $appliedAt = gmdate('Y-m-d H:i:s', $now - (16 * 86400));

        // Seed 2 rules: a winning rule & a fragile rule near archive threshold (0.600)
        $winRuleId = 'dddd1111-1111-4111-8111-111111111111';
        $fragileRuleId = 'dddd2222-2222-4222-8222-222222222222';
        $this->pdo->prepare(
            "INSERT INTO agent_learned_rules (id, workspace_id, task_type, industry_tag, rule_title, rule_text, confidence_weight, approval_status, created_at)
             VALUES (?, ?, 'content_brief', 'automotive', 'Winning Rule', 'Proven winner.', 1.000, 'active', ?)"
        )->execute([$winRuleId, $this->wsAId, gmdate('Y-m-d H:i:s', $now - 86400)]);
        $this->pdo->prepare(
            "INSERT INTO agent_learned_rules (id, workspace_id, task_type, industry_tag, rule_title, rule_text, confidence_weight, approval_status, created_at)
             VALUES (?, ?, 'content_brief', 'automotive', 'Fragile Rule', 'Weak advice.', 0.600, 'active', ?)"
        )->execute([$fragileRuleId, $this->wsAId, gmdate('Y-m-d H:i:s', $now - 86400)]);

        $winUrl = 'https://rrcw.com.au/ceramic-coating';
        $loseUrl = 'https://rrcw.com.au/window-tinting';

        // Seed baseline GSC snapshots (pre-deploy: 20 days ago) and post-deploy snapshots (5 days ago) + another site baseline page
        $preDate = gmdate('Y-m-d', $now - (22 * 86400));
        $postDate = gmdate('Y-m-d', $now - (5 * 86400));
        $insGsc = $this->pdo->prepare(
            'INSERT INTO gsc_page_query_snapshots (id, workspace_id, project_id, snapshot_date, page_url, page_url_hash, query_text, query_hash, clicks, impressions, ctr, avg_position, synced_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        // Win URL leaps from 10 clicks/pos 12 -> 80 clicks/pos 3
        $insGsc->execute(['g1', $this->wsAId, $this->projAId, $preDate, $winUrl, hash('sha256', $winUrl), 'ceramic coating', hash('sha256', 'ceramic coating'), 10, 500, 0.02, 12.0, gmdate('Y-m-d H:i:s')]);
        $insGsc->execute(['g2', $this->wsAId, $this->projAId, $postDate, $winUrl, hash('sha256', $winUrl), 'ceramic coating', hash('sha256', 'ceramic coating'), 80, 1000, 0.08, 3.0, gmdate('Y-m-d H:i:s')]);
        // Lose URL collapses from 100 clicks/pos 3 -> 10 clicks/pos 18
        $insGsc->execute(['g3', $this->wsAId, $this->projAId, $preDate, $loseUrl, hash('sha256', $loseUrl), 'window tinting', hash('sha256', 'window tinting'), 100, 1000, 0.10, 3.0, gmdate('Y-m-d H:i:s')]);
        $insGsc->execute(['g4', $this->wsAId, $this->projAId, $postDate, $loseUrl, hash('sha256', $loseUrl), 'window tinting', hash('sha256', 'window tinting'), 10, 1000, 0.01, 18.0, gmdate('Y-m-d H:i:s')]);

        $winEpId = 'eeee1111-1111-4111-8111-111111111111';
        $loseEpId = 'eeee2222-2222-4222-8222-222222222222';
        $insEp = $this->pdo->prepare(
            "INSERT INTO agent_episodes (id, workspace_id, project_id, task_type, target_url, primary_keyword, industry_tag, serp_context_json, retrieved_rule_ids_json, prompt_hash, agent_output_json, critic_score, critic_passed, critic_report_json, team_status, applied_at, baseline_clicks, baseline_impressions, baseline_ctr, baseline_position, model_used, created_at)
             VALUES (?, ?, ?, 'content_brief', ?, ?, 'automotive', '{}', ?, ?, '{}', 96, 1, '{}', 'pending_review', NULL, NULL, NULL, NULL, NULL, 'gemini-4-hydrogen', ?)"
        );
        $insEp->execute([$winEpId, $this->wsAId, $this->projAId, $winUrl, 'ceramic coating', json_encode([$winRuleId]), hash('sha256', 'w'), gmdate('Y-m-d H:i:s')]);
        $insEp->execute([$loseEpId, $this->wsAId, $this->projAId, $loseUrl, 'window tinting', json_encode([$fragileRuleId]), hash('sha256', 'l'), gmdate('Y-m-d H:i:s')]);

        // Analyst cannot mark episode applied_live (403); SEO Lead can (201)
        $analystToken = $this->loginToken('analyst-a@sldm.com', 'AnalystPass123!');
        $leadToken = $this->loginToken('lead-a@sldm.com', 'LeadPass123!');
        $this->assertSame(403, $this->dispatch('POST', "/agent/episodes/{$winEpId}/feedback", ['action' => 'applied_live'], ['authorization' => 'Bearer ' . $analystToken])->status());
        $this->assertSame(201, $this->dispatch('POST', "/agent/episodes/{$winEpId}/feedback", ['action' => 'applied_live'], ['authorization' => 'Bearer ' . $leadToken])->status());
        $this->assertSame(201, $this->dispatch('POST', "/agent/episodes/{$loseEpId}/feedback", ['action' => 'applied_live'], ['authorization' => 'Bearer ' . $leadToken])->status());

        // Override baseline & applied_at 16 days ago to test Day 14 evaluation window cleanly
        $this->pdo->prepare('UPDATE agent_episodes SET applied_at = ?, baseline_clicks = 10, baseline_impressions = 500, baseline_ctr = 0.02, baseline_position = 12.0 WHERE id = ?')->execute([$appliedAt, $winEpId]);
        $this->pdo->prepare('UPDATE agent_episodes SET applied_at = ?, baseline_clicks = 100, baseline_impressions = 1000, baseline_ctr = 0.10, baseline_position = 3.0 WHERE id = ?')->execute([$appliedAt, $loseEpId]);

        $calibrator = new WeightCalibrator($this->pdo, new EmbeddingClient('gemini', '', 'text-embedding-004', 20, $this->embeddingTransport));
        $outcomeStats = $calibrator->evaluateAppliedOutcomes($now);

        $this->assertSame(2, $outcomeStats['evaluated14d']);
        $this->assertGreaterThanOrEqual(1, $outcomeStats['rulesPromoted']);
        $this->assertGreaterThanOrEqual(1, $outcomeStats['rulesPenalized']);
        $this->assertGreaterThanOrEqual(1, $outcomeStats['regressionRulesCreated']);

        $winEp = $this->pdo->query("SELECT reward_score FROM agent_episodes WHERE id = '{$winEpId}'")->fetch();
        $loseEp = $this->pdo->query("SELECT reward_score FROM agent_episodes WHERE id = '{$loseEpId}'")->fetch();
        $this->assertGreaterThanOrEqual(3.0, (float) $winEp['reward_score']);
        $this->assertLessThanOrEqual(-3.0, (float) $loseEp['reward_score']);

        $winRule = $this->pdo->query("SELECT confidence_weight, win_count, approval_status FROM agent_learned_rules WHERE id = '{$winRuleId}'")->fetch();
        $fragileRule = $this->pdo->query("SELECT confidence_weight, loss_count, approval_status FROM agent_learned_rules WHERE id = '{$fragileRuleId}'")->fetch();
        $this->assertEqualsWithDelta(1.150, (float) $winRule['confidence_weight'], 0.001);
        $this->assertSame(1, (int) $winRule['win_count']);
        $this->assertEqualsWithDelta(0.300, (float) $fragileRule['confidence_weight'], 0.001);
        $this->assertSame(1, (int) $fragileRule['loss_count']);
        $this->assertSame('archived', $fragileRule['approval_status']);

        // Seed baseline weight row + calibrate via Spearman rank correlation
        $this->pdo->prepare(
            "INSERT INTO seo_scoring_weights (id, workspace_id, industry_tag, weight_ref_domains, weight_domain_rank, weight_exact_title, weight_homepage, weight_content_length, weight_entity_coverage, weight_schema_presence, sample_size, updated_at)
             VALUES ('ffff1111-1111-4111-8111-111111111111', ?, 'automotive', 0.4500, 0.2500, 0.1500, 0.1500, 0.2000, 0.2500, 0.1500, 0, ?)"
        )->execute([$this->wsAId, gmdate('Y-m-d H:i:s', $now)]);

        $this->assertEqualsWithDelta(1.0, $calibrator->computeSpearmanRho([10, 20, 30, 40], [1, 2, 3, 4]), 0.0001);
        $this->assertEqualsWithDelta(-1.0, $calibrator->computeSpearmanRho([40, 30, 20, 10], [1, 2, 3, 4]), 0.0001);

        $serpObs = [];
        for ($rank = 1; $rank <= 10; $rank++) {
            $strength = 11 - $rank;
            $serpObs[] = [
                'rank' => $rank,
                'referringDomains' => $strength * 50,
                'domainRank' => $strength * 8,
                'exactTitleMatch' => $rank % 2 === 0 ? 1 : 0, // orthogonal
                'isHomepage' => 0,                            // constant -> 0 correlation -> floored
                'wordCount' => 1000 + ($strength * 150),
                'entityCoverage' => 0.4 + ($strength * 0.05),
                'hasSchema' => $rank <= 7 ? 1 : 0,
            ];
        }

        $calResult = $calibrator->calibrateIndustryWeights($this->wsAId, 'automotive', $serpObs);
        $this->assertSame(10, $calResult['sampleSize']);
        $this->assertGreaterThan(0.2, $calResult['spearmanRho']);
        // Exact KD weight sum stays normalized at 1.0000
        $kdWeightSum = $calResult['weightRefDomains'] + $calResult['weightDomainRank'] + $calResult['weightExactTitle'] + $calResult['weightHomepage'];
        $this->assertEqualsWithDelta(1.0, $kdWeightSum, 0.002);

        $analytics = $this->dispatch('GET', '/agent/analytics', [], ['authorization' => 'Bearer ' . $analystToken]);
        $this->assertSame(200, $analytics->status());
        $data = $analytics->payload()['data'];
        $this->assertSame(2, $data['episodes']['total']);
        $this->assertSame(2, $data['episodes']['approved']);
        $this->assertSame(100.0, $data['episodes']['approvalRatePct']);
        $this->assertGreaterThanOrEqual(1, $data['rules']['active']);
        $this->assertSame(1, $data['rules']['archived']);
        $this->assertCount(1, $data['calibratedWeights']);
        $this->assertSame('automotive', $data['calibratedWeights'][0]['industryTag']);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function dispatch(string $method, string $path, array $body = [], array $headers = []): Response
    {
        $query = [];
        $cleanPath = $path;
        $question = strpos($path, '?');
        if ($question !== false) {
            $cleanPath = substr($path, 0, $question);
            parse_str(substr($path, $question + 1), $query);
        }
        return $this->router->dispatch(new Request($method, $cleanPath, $headers, $query, $body, [], '127.0.0.1', 'PHPUnit/11.0'));
    }

    private function loginToken(string $email, string $password): string
    {
        $res = $this->dispatch('POST', '/auth/login', ['email' => $email, 'password' => $password]);
        $this->assertSame(200, $res->status());
        return (string) $res->payload()['data']['accessToken'];
    }

    private function buildRouter(): Router
    {
        return AppFactory::createRouter($this->pdo, [
            'app' => ['debug' => true, 'cors_origin' => '*'],
            'auth' => [
                'jwt_secret' => 'test-phase5-jwt-secret-key-min-32-chars',
                'access_ttl_seconds' => 900,
                'refresh_ttl_days' => 30,
                'cookie_secure' => false,
            ],
            'llm' => [
                'provider' => 'gemini',
                'api_key' => '',
                'model' => 'gemini-4-hydrogen',
                'embedding_model' => 'text-embedding-004',
            ],
            'agent_transports' => [
                'embedding' => $this->embeddingTransport,
                'llm' => $this->llmTransport,
            ],
        ]);
    }

    private function seedData(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO workspaces (id, name, default_country_code, default_location_code, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->wsAId, 'SLDM A', 'AU', 2036, $now]);
        $this->pdo->prepare('INSERT INTO workspaces (id, name, default_country_code, default_location_code, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->wsBId, 'Other B', 'AU', 2036, $now]);

        $this->pdo->prepare('INSERT INTO users (id, email, password_hash, full_name, is_active, created_at) VALUES (?, ?, ?, ?, 1, ?)')
            ->execute([$this->adminAId, 'admin-a@sldm.com', password_hash('AdminPass123!', PASSWORD_BCRYPT, ['cost' => 10]), 'Admin A', $now]);
        $this->pdo->prepare('INSERT INTO users (id, email, password_hash, full_name, is_active, created_at) VALUES (?, ?, ?, ?, 1, ?)')
            ->execute([$this->leadAId, 'lead-a@sldm.com', password_hash('LeadPass123!', PASSWORD_BCRYPT, ['cost' => 10]), 'Lead A', $now]);
        $this->pdo->prepare('INSERT INTO users (id, email, password_hash, full_name, is_active, created_at) VALUES (?, ?, ?, ?, 1, ?)')
            ->execute([$this->analystAId, 'analyst-a@sldm.com', password_hash('AnalystPass123!', PASSWORD_BCRYPT, ['cost' => 10]), 'Analyst A', $now]);
        $this->pdo->prepare('INSERT INTO users (id, email, password_hash, full_name, is_active, created_at) VALUES (?, ?, ?, ?, 1, ?)')
            ->execute([$this->adminBId, 'admin-b@other.com', password_hash('OtherPass123!', PASSWORD_BCRYPT, ['cost' => 10]), 'Admin B', $now]);

        $this->pdo->prepare('INSERT INTO workspace_members (workspace_id, user_id, role, created_at) VALUES (?, ?, ?, ?)')->execute([$this->wsAId, $this->adminAId, 'admin', $now]);
        $this->pdo->prepare('INSERT INTO workspace_members (workspace_id, user_id, role, created_at) VALUES (?, ?, ?, ?)')->execute([$this->wsAId, $this->leadAId, 'seo_lead', $now]);
        $this->pdo->prepare('INSERT INTO workspace_members (workspace_id, user_id, role, created_at) VALUES (?, ?, ?, ?)')->execute([$this->wsAId, $this->analystAId, 'analyst', $now]);
        $this->pdo->prepare('INSERT INTO workspace_members (workspace_id, user_id, role, created_at) VALUES (?, ?, ?, ?)')->execute([$this->wsBId, $this->adminBId, 'admin', $now]);

        $this->pdo->prepare(
            "INSERT INTO projects (id, workspace_id, domain, name, industry_tag, status, created_at) VALUES (?, ?, 'rrcw.com.au', 'RRCW', 'automotive', 'active', ?)"
        )->execute([$this->projAId, $this->wsAId, $now]);
    }

    private function createSchema(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE workspaces (id TEXT PRIMARY KEY, name TEXT NOT NULL, default_country_code TEXT NOT NULL DEFAULT "AU", default_location_code INTEGER NOT NULL DEFAULT 2036, created_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE users (id TEXT PRIMARY KEY, email TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL, full_name TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1, last_login_at TEXT NULL, created_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE workspace_members (workspace_id TEXT NOT NULL, user_id TEXT NOT NULL, role TEXT NOT NULL, created_at TEXT NOT NULL, PRIMARY KEY (workspace_id, user_id))');
        $pdo->exec('CREATE TABLE auth_sessions (id TEXT PRIMARY KEY, user_id TEXT NOT NULL, workspace_id TEXT NOT NULL, token_family_id TEXT NOT NULL, refresh_token_hash TEXT NOT NULL UNIQUE, ip_address TEXT NOT NULL, user_agent TEXT NOT NULL, expires_at TEXT NOT NULL, revoked_at TEXT NULL, created_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE auth_rate_limits (rate_key TEXT PRIMARY KEY, attempts INTEGER NOT NULL DEFAULT 1, window_expires_at TEXT NOT NULL)');
        $pdo->exec("CREATE TABLE projects (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, client_id TEXT NULL, domain TEXT NOT NULL, name TEXT NOT NULL, industry_tag TEXT NOT NULL DEFAULT 'general', cms TEXT NULL, business_category TEXT NULL, primary_country TEXT NULL, preferred_locale TEXT NULL DEFAULT 'en-AU', target_location_code INTEGER NOT NULL DEFAULT 2036, target_language_code TEXT NOT NULL DEFAULT 'en', target_locations_json TEXT NULL, target_search_engines_json TEXT NULL, status TEXT NOT NULL DEFAULT 'active', seo_score INTEGER NULL, last_audit_at TEXT NULL, gsc_property_uri TEXT NULL, gsc_oauth_tokens_enc TEXT NULL, share_token TEXT NULL UNIQUE, created_at TEXT NOT NULL)");
        $pdo->exec('CREATE TABLE keyword_metrics_cache (cache_key TEXT PRIMARY KEY, keyword_normalized TEXT NOT NULL, location_code INTEGER NOT NULL, language_code TEXT NOT NULL, search_volume INTEGER NOT NULL DEFAULT 0, cpc REAL NOT NULL DEFAULT 0.0, competition REAL NULL, kd_score INTEGER NOT NULL DEFAULT 0, intent_label TEXT NOT NULL DEFAULT "informational", monthly_trends_json TEXT NULL, top_serp_snapshot_json TEXT NULL, source_provider TEXT NOT NULL DEFAULT "dataforseo", fetched_at TEXT NOT NULL, expires_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE gsc_page_query_snapshots (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, snapshot_date TEXT NOT NULL, page_url TEXT NOT NULL, page_url_hash TEXT NOT NULL, query_text TEXT NOT NULL, query_hash TEXT NOT NULL, clicks INTEGER NOT NULL DEFAULT 0, impressions INTEGER NOT NULL DEFAULT 0, ctr REAL NOT NULL DEFAULT 0.0, avg_position REAL NOT NULL DEFAULT 0.0, source TEXT NOT NULL DEFAULT "gsc_api", synced_at TEXT NOT NULL, UNIQUE (project_id, snapshot_date, page_url_hash, query_hash))');
        $pdo->exec('CREATE TABLE crawled_pages (id TEXT PRIMARY KEY, audit_run_id TEXT NOT NULL, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, url TEXT NOT NULL, url_hash TEXT NOT NULL, status_code INTEGER NOT NULL DEFAULT 0, title TEXT NULL, title_pixel_width INTEGER NOT NULL DEFAULT 0, meta_description TEXT NULL, meta_pixel_width INTEGER NOT NULL DEFAULT 0, h1_text TEXT NULL, headings_outline_json TEXT NULL, word_count INTEGER NOT NULL DEFAULT 0, canonical_url TEXT NULL, canonical_status TEXT NOT NULL DEFAULT "missing", is_client_rendered INTEGER NOT NULL DEFAULT 0, hreflang_json TEXT NULL, schema_types_json TEXT NULL, internal_links_count INTEGER NOT NULL DEFAULT 0, external_links_count INTEGER NOT NULL DEFAULT 0, images_missing_alt INTEGER NOT NULL DEFAULT 0, content_hash TEXT NULL, issues_json TEXT NOT NULL, crawled_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE agent_episodes (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, user_id TEXT NULL, task_type TEXT NOT NULL, target_url TEXT NULL, primary_keyword TEXT NOT NULL DEFAULT "", industry_tag TEXT NOT NULL DEFAULT "general", serp_context_json TEXT NOT NULL, retrieved_rule_ids_json TEXT NULL, prompt_hash TEXT NOT NULL, agent_output_json TEXT NOT NULL, critic_score INTEGER NOT NULL DEFAULT 0, critic_passed INTEGER NOT NULL DEFAULT 0, critic_report_json TEXT NOT NULL, repair_attempts INTEGER NOT NULL DEFAULT 0, team_status TEXT NOT NULL DEFAULT "pending_review", applied_at TEXT NULL, baseline_clicks INTEGER NULL, baseline_impressions INTEGER NULL, baseline_ctr REAL NULL, baseline_position REAL NULL, outcome_14d_evaluated_at TEXT NULL, outcome_28d_evaluated_at TEXT NULL, reward_score REAL NULL, model_used TEXT NOT NULL, duration_ms INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE team_feedback_ledger (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, episode_id TEXT NOT NULL, reviewer_user_id TEXT NULL, action TEXT NOT NULL, reason_code TEXT NULL, reviewer_notes TEXT NULL, agent_output_json TEXT NOT NULL, team_corrected_output_json TEXT NULL, diff_summary_json TEXT NULL, distilled_at TEXT NULL, created_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE agent_learned_rules (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, source_episode_id TEXT NULL, task_type TEXT NOT NULL, industry_tag TEXT NOT NULL DEFAULT "*", rule_title TEXT NOT NULL, rule_text TEXT NOT NULL, bad_snippet TEXT NULL, good_snippet TEXT NULL, embedding_blob BLOB NULL, embedding_dims INTEGER NOT NULL DEFAULT 0, confidence_weight REAL NOT NULL DEFAULT 1.000, win_count INTEGER NOT NULL DEFAULT 0, loss_count INTEGER NOT NULL DEFAULT 0, approval_status TEXT NOT NULL DEFAULT "active", approved_by TEXT NULL, last_reinforced_at TEXT NULL, created_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE seo_scoring_weights (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, industry_tag TEXT NOT NULL, weight_ref_domains REAL NOT NULL DEFAULT 0.4500, weight_domain_rank REAL NOT NULL DEFAULT 0.2500, weight_exact_title REAL NOT NULL DEFAULT 0.1500, weight_homepage REAL NOT NULL DEFAULT 0.1500, weight_content_length REAL NOT NULL DEFAULT 0.2000, weight_entity_coverage REAL NOT NULL DEFAULT 0.2500, weight_schema_presence REAL NOT NULL DEFAULT 0.1500, spearman_rho REAL NULL, sample_size INTEGER NOT NULL DEFAULT 0, calibrated_at TEXT NULL, updated_at TEXT NOT NULL, UNIQUE (workspace_id, industry_tag))');
    }
}
