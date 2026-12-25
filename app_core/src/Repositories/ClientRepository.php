<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\AuthContract;
use App\Core\HttpException;
use App\Core\Uuid;
use PDO;

final class ClientRepository extends TenantRepository
{
    private function atomic(callable $operation): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $operation();
        }
        $this->pdo->beginTransaction();
        try {
            $result = $operation();
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
    }

    public function ensureDefaultClient(): void
    {
        $count = (int) $this->fetchOneScoped(
            'SELECT COUNT(*) AS total FROM clients WHERE workspace_id = :workspace_id',
            []
        )['total'];
        if ($count === 0) {
            $workspace = $this->fetchOneScoped(
                'SELECT name FROM workspaces WHERE id = :workspace_id AND id = :id',
                ['id' => $this->workspaceId()]
            );
            $this->insertClient(
                Uuid::v4(),
                (string) ($workspace['name'] ?? 'Client'),
                'active',
                null,
                'monthly'
            );
        }

        $fallback = $this->fetchOneScoped(
            'SELECT id FROM clients WHERE workspace_id = :workspace_id ORDER BY created_at ASC LIMIT 1',
            []
        );
        if ($fallback === null) {
            return;
        }
        $stmt = $this->pdo->prepare(
            'UPDATE projects SET client_id = :client_id
             WHERE workspace_id = :workspace_id AND (client_id IS NULL OR client_id = \'\')'
        );
        $stmt->execute([
            'client_id' => $fallback['id'],
            'workspace_id' => $this->workspaceId(),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAll(): array
    {
        $this->ensureDefaultClient();
        $rows = $this->fetchAllScoped(
            'SELECT id, company_name, status, retainer_amount, retainer_cycle, created_at
             FROM clients WHERE workspace_id = :workspace_id
             ORDER BY company_name ASC'
        );
        $projectsByClient = $this->projectsByClient();
        return array_map(
            fn (array $row): array => $this->formatClient($row, $projectsByClient[(string) $row['id']] ?? []),
            $rows
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function findOrFail(string $clientId): array
    {
        $this->ensureDefaultClient();
        $row = $this->fetchOneScoped(
            'SELECT id, company_name, status, retainer_amount, retainer_cycle, created_at
             FROM clients WHERE id = :id AND workspace_id = :workspace_id LIMIT 1',
            ['id' => $clientId]
        );
        if ($row === null) {
            throw new HttpException(404, 'client_not_found', 'Client not found.');
        }
        return $this->formatClient($row);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        $name = trim((string) ($input['companyName'] ?? ''));
        if ($name === '') {
            throw new HttpException(422, 'validation_error', 'Company name is required.');
        }
        $id = Uuid::v4();
        $this->insertClient(
            $id,
            $name,
            $this->status((string) ($input['status'] ?? 'active')),
            $this->retainer($input['retainerAmount'] ?? null),
            $this->cycle((string) ($input['retainerCycle'] ?? 'monthly'))
        );
        return $this->findOrFail($id);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(string $clientId, array $input): array
    {
        $current = $this->findOrFail($clientId);
        $name = array_key_exists('companyName', $input) ? trim((string) $input['companyName']) : (string) $current['companyName'];
        if ($name === '') {
            throw new HttpException(422, 'validation_error', 'Company name is required.');
        }
        $this->executeScoped(
            'UPDATE clients
             SET company_name = :company_name, status = :status, retainer_amount = :retainer_amount, retainer_cycle = :retainer_cycle
             WHERE id = :id AND workspace_id = :workspace_id',
            [
                'id' => $clientId,
                'company_name' => substr($name, 0, 150),
                'status' => $this->status((string) ($input['status'] ?? $current['status'])),
                'retainer_amount' => array_key_exists('retainerAmount', $input) ? $this->retainer($input['retainerAmount']) : $current['retainerAmount'],
                'retainer_cycle' => $this->cycle((string) ($input['retainerCycle'] ?? $current['retainerCycle'])),
            ]
        );
        return $this->findOrFail($clientId);
    }

    public function delete(string $clientId): void
    {
        $this->atomic(fn () => $this->deleteWithProjects($clientId));
    }

    private function deleteWithProjects(string $clientId): void
    {
        $this->findOrFail($clientId);
        $projects = $this->fetchAllScoped(
            'SELECT id FROM projects WHERE workspace_id = :workspace_id AND client_id = :client_id',
            ['client_id' => $clientId]
        );
        $projectRepo = new ProjectRepository($this->pdo, $this->context);
        foreach ($projects as $project) {
            $projectRepo->delete((string) $project['id']);
        }
        $this->executeScoped('DELETE FROM client_assignments WHERE workspace_id = :workspace_id AND client_id = :client_id', ['client_id' => $clientId]);
        $this->executeScoped('DELETE FROM client_notes WHERE workspace_id = :workspace_id AND client_id = :client_id', ['client_id' => $clientId]);
        $this->executeScoped('DELETE FROM client_contacts WHERE workspace_id = :workspace_id AND client_id = :client_id', ['client_id' => $clientId]);
        $this->executeScoped('DELETE FROM clients WHERE workspace_id = :workspace_id AND id = :id', ['id' => $clientId]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function addContact(string $clientId, array $input): array
    {
        return $this->atomic(fn () => $this->insertContact($clientId, $input));
    }

    private function insertContact(string $clientId, array $input): array
    {
        $this->findOrFail($clientId);
        $name = trim((string) ($input['name'] ?? ''));
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new HttpException(422, 'validation_error', 'Contact name and a valid email are required.');
        }
        $id = Uuid::v4();
        $primary = !empty($input['isPrimary']);
        if ($primary) {
            $this->executeScoped(
                'UPDATE client_contacts SET is_primary = 0 WHERE workspace_id = :workspace_id AND client_id = :client_id',
                ['client_id' => $clientId]
            );
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO client_contacts (id, workspace_id, client_id, name, email, role_title, is_primary, created_at)
             VALUES (:id, :workspace_id, :client_id, :name, :email, :role_title, :is_primary, :created_at)'
        );
        $stmt->execute([
            'id' => $id,
            'workspace_id' => $this->workspaceId(),
            'client_id' => $clientId,
            'name' => substr($name, 0, 120),
            'email' => substr($email, 0, 190),
            'role_title' => trim((string) ($input['roleTitle'] ?? '')) ?: null,
            'is_primary' => $primary ? 1 : 0,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        return $this->findOrFail($clientId);
    }

    public function deleteContact(string $clientId, string $contactId): array
    {
        $this->findOrFail($clientId);
        $this->executeScoped(
            'DELETE FROM client_contacts WHERE workspace_id = :workspace_id AND client_id = :client_id AND id = :id',
            ['client_id' => $clientId, 'id' => $contactId]
        );
        return $this->findOrFail($clientId);
    }

    public function addNote(string $clientId, string $note): array
    {
        $this->findOrFail($clientId);
        $text = trim($note);
        if ($text === '') {
            throw new HttpException(422, 'validation_error', 'Note text is required.');
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO client_notes (id, workspace_id, client_id, author_id, note, created_at)
             VALUES (:id, :workspace_id, :client_id, :author_id, :note, :created_at)'
        );
        $stmt->execute([
            'id' => Uuid::v4(),
            'workspace_id' => $this->workspaceId(),
            'client_id' => $clientId,
            'author_id' => $this->userId(),
            'note' => $text,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        return $this->findOrFail($clientId);
    }

    public function deleteNote(string $clientId, string $noteId): array
    {
        $this->findOrFail($clientId);
        $this->executeScoped(
            'DELETE FROM client_notes WHERE workspace_id = :workspace_id AND client_id = :client_id AND id = :id',
            ['client_id' => $clientId, 'id' => $noteId]
        );
        return $this->findOrFail($clientId);
    }

    public function assign(string $clientId, string $userId): array
    {
        $this->findOrFail($clientId);
        $member = $this->fetchOneScoped(
            'SELECT user_id FROM workspace_members WHERE workspace_id = :workspace_id AND user_id = :user_id LIMIT 1',
            ['user_id' => $userId]
        );
        if ($member === null) {
            throw new HttpException(404, 'member_not_found', 'That person is not a member of this workspace.');
        }
        $existing = $this->fetchOneScoped(
            'SELECT id FROM client_assignments WHERE workspace_id = :workspace_id AND client_id = :client_id AND user_id = :user_id LIMIT 1',
            ['client_id' => $clientId, 'user_id' => $userId]
        );
        if ($existing === null) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO client_assignments (id, workspace_id, client_id, user_id, created_at)
                 VALUES (:id, :workspace_id, :client_id, :user_id, :created_at)'
            );
            $stmt->execute([
                'id' => Uuid::v4(),
                'workspace_id' => $this->workspaceId(),
                'client_id' => $clientId,
                'user_id' => $userId,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }
        return $this->findOrFail($clientId);
    }

    public function unassign(string $clientId, string $userId): array
    {
        $this->findOrFail($clientId);
        $this->executeScoped(
            'DELETE FROM client_assignments WHERE workspace_id = :workspace_id AND client_id = :client_id AND user_id = :user_id',
            ['client_id' => $clientId, 'user_id' => $userId]
        );
        return $this->findOrFail($clientId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function teamMembers(): array
    {
        $this->ensureDefaultClient();
        $rows = $this->fetchAllScoped(
            'SELECT u.id, u.email, u.full_name, u.is_active, wm.role
             FROM workspace_members wm
             INNER JOIN users u ON u.id = wm.user_id
             WHERE wm.workspace_id = :workspace_id
             ORDER BY u.full_name ASC'
        );
        $assignments = $this->fetchAllScoped(
            'SELECT client_id, user_id FROM client_assignments WHERE workspace_id = :workspace_id'
        );
        $byUser = [];
        foreach ($assignments as $assignment) {
            $byUser[(string) $assignment['user_id']][] = (string) $assignment['client_id'];
        }
        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'email' => (string) $row['email'],
            'fullName' => (string) $row['full_name'],
            'role' => (string) $row['role'],
            'isActive' => (int) $row['is_active'] === 1,
            'assignedClientIds' => $byUser[(string) $row['id']] ?? [],
        ], $rows);
    }

    public function setMemberStatus(string $userId, bool $isActive): void
    {
        $this->atomic(fn () => $this->changeStatus($userId, $isActive));
    }

    private function changeStatus(string $userId, bool $isActive): void
    {
        $member = $this->fetchOneScoped(
            'SELECT u.id, u.is_active FROM users u JOIN workspace_members wm ON wm.user_id = u.id
             WHERE wm.workspace_id = :workspace_id AND wm.user_id = :user_id LIMIT 1'
             . ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''),
            ['user_id' => $userId]
        );
        if ($member === null) {
            throw new HttpException(404, 'member_not_found', 'Team member not found.');
        }
        $userId = (string) $member['id'];
        if ($userId === $this->userId() && !$isActive) {
            throw new HttpException(422, 'validation_error', 'You cannot deactivate your own account.');
        }
        if ((bool) $member['is_active'] === $isActive) {
            return;
        }
        // Account status is global until the schema supports per-membership suspension.
        if ($this->fetchOneScoped(
            'SELECT user_id FROM workspace_members WHERE user_id = :id AND workspace_id <> :workspace_id LIMIT 1',
            ['id' => $userId]
        ) !== null) {
            throw new HttpException(409, 'shared_account', 'Cannot change account status across multiple workspaces.');
        }
        if (!$isActive) {
            $this->executeScoped(
                'UPDATE auth_sessions SET revoked_at = :now WHERE workspace_id = :workspace_id AND user_id = :id AND revoked_at IS NULL',
                ['now' => gmdate('Y-m-d H:i:s'), 'id' => $userId]
            );
        }
        $stmt = $this->pdo->prepare('UPDATE users SET is_active = :is_active WHERE id = :id');
        $stmt->execute(['is_active' => $isActive ? 1 : 0, 'id' => $userId]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function invite(array $input): array
    {
        $validated = AuthContract::validateInvite($input);
        $validated['clientId'] = $input['clientId'] ?? '';
        return $this->atomic(fn () => $this->insertMember($validated));
    }

    private function insertMember(array $input): array
    {
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $fullName = trim((string) ($input['fullName'] ?? ''));
        $role = (string) ($input['role'] ?? 'analyst');
        $password = (string) ($input['password'] ?? '');
        $clientId = trim((string) ($input['clientId'] ?? ''));
        if ($clientId !== '') {
            $this->findOrFail($clientId);
        }

        $existing = $this->pdo->prepare('SELECT id, full_name FROM users WHERE email = :email LIMIT 1');
        $existing->execute(['email' => $email]);
        $user = $existing->fetch();
        $now = gmdate('Y-m-d H:i:s');
        if (is_array($user)) {
            $userId = (string) $user['id'];
            $fullName = (string) $user['full_name'];
            $member = $this->fetchOneScoped(
                'SELECT user_id FROM workspace_members WHERE workspace_id = :workspace_id AND user_id = :user_id LIMIT 1',
                ['user_id' => $userId]
            );
            if ($member !== null) {
                throw new HttpException(409, 'member_exists', 'This user is already a member of the workspace.');
            }
        } else {
            $userId = Uuid::v4();
            $insert = $this->pdo->prepare(
                'INSERT INTO users (id, email, password_hash, full_name, is_active, created_at)
                 VALUES (:id, :email, :password_hash, :full_name, 1, :created_at)'
            );
            $insert->execute([
                'id' => $userId,
                'email' => $email,
                'password_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]),
                'full_name' => substr($fullName, 0, 120),
                'created_at' => $now,
            ]);
        }
        $memberInsert = $this->pdo->prepare(
            'INSERT INTO workspace_members (workspace_id, user_id, role, created_at)
             VALUES (:workspace_id, :user_id, :role, :created_at)'
        );
        $memberInsert->execute([
            'workspace_id' => $this->workspaceId(),
            'user_id' => $userId,
            'role' => $role,
            'created_at' => $now,
        ]);
        if ($clientId !== '') {
            $this->assign($clientId, $userId);
        }
        return ['member' => ['id' => $userId, 'email' => $email, 'fullName' => $fullName, 'role' => $role]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function websites(string $clientId): array
    {
        $this->findOrFail($clientId);
        $repo = new ProjectRepository($this->pdo, $this->context);
        return array_values(array_filter(
            $repo->listAll(),
            static fn (array $project): bool => ($project['clientId'] ?? null) === $clientId
        ));
    }

    private function insertClient(string $id, string $name, string $status, ?float $retainer, string $cycle): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO clients (id, workspace_id, company_name, status, retainer_amount, retainer_cycle, created_at)
             VALUES (:id, :workspace_id, :company_name, :status, :retainer_amount, :retainer_cycle, :created_at)'
        );
        $stmt->execute([
            'id' => $id,
            'workspace_id' => $this->workspaceId(),
            'company_name' => substr($name, 0, 150),
            'status' => $status,
            'retainer_amount' => $retainer,
            'retainer_cycle' => $cycle,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>>|null $preloadedWebsites
     * @return array<string, mixed>
     */
    private function formatClient(array $row, ?array $preloadedWebsites = null): array
    {
        $clientId = (string) $row['id'];
        $contacts = $this->fetchAllScoped(
            'SELECT id, name, email, role_title, is_primary, created_at
             FROM client_contacts WHERE workspace_id = :workspace_id AND client_id = :client_id
             ORDER BY is_primary DESC, name ASC',
            ['client_id' => $clientId]
        );
        $notes = $this->fetchAllScoped(
            'SELECT id, note, created_at FROM client_notes
             WHERE workspace_id = :workspace_id AND client_id = :client_id
             ORDER BY created_at DESC',
            ['client_id' => $clientId]
        );
        $assignments = $this->fetchAllScoped(
            'SELECT a.id, a.user_id, a.created_at, u.email, u.full_name, u.is_active, wm.role
             FROM client_assignments a
             INNER JOIN users u ON u.id = a.user_id
             INNER JOIN workspace_members wm ON wm.user_id = a.user_id AND wm.workspace_id = a.workspace_id
             WHERE a.workspace_id = :workspace_id AND a.client_id = :client_id
             ORDER BY u.full_name ASC',
            ['client_id' => $clientId]
        );
        $websites = $preloadedWebsites ?? $this->websitesWithoutEnsure($clientId);
        $scores = array_values(array_filter(array_map(
            static fn (array $site): ?int => isset($site['seoScore']) && $site['seoScore'] !== null ? (int) $site['seoScore'] : null,
            $websites
        ), static fn (?int $score): bool => $score !== null));

        return [
            'id' => $clientId,
            'companyName' => (string) $row['company_name'],
            'status' => (string) $row['status'],
            'retainerAmount' => $row['retainer_amount'] !== null ? (float) $row['retainer_amount'] : null,
            'retainerCycle' => (string) $row['retainer_cycle'],
            'createdAt' => (string) $row['created_at'],
            'healthScore' => $scores === [] ? null : (int) round(array_sum($scores) / count($scores)),
            'contacts' => array_map(static fn (array $contact): array => [
                'id' => (string) $contact['id'],
                'name' => (string) $contact['name'],
                'email' => (string) $contact['email'],
                'roleTitle' => $contact['role_title'] !== null ? (string) $contact['role_title'] : null,
                'isPrimary' => (int) $contact['is_primary'] === 1,
                'createdAt' => (string) $contact['created_at'],
            ], $contacts),
            'notes' => array_map(static fn (array $note): array => [
                'id' => (string) $note['id'],
                'note' => (string) $note['note'],
                'createdAt' => (string) $note['created_at'],
            ], $notes),
            'assignments' => array_map(static fn (array $assignment): array => [
                'id' => (string) $assignment['id'],
                'user' => [
                    'id' => (string) $assignment['user_id'],
                    'email' => (string) $assignment['email'],
                    'fullName' => (string) $assignment['full_name'],
                    'isActive' => (int) $assignment['is_active'] === 1,
                    'role' => ['name' => (string) $assignment['role']],
                ],
            ], $assignments),
            'websites' => $websites,
        ];
    }

    /**
     * Batch-loads all workspace projects once grouped by client_id to avoid N+1 queries.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function projectsByClient(): array
    {
        $repo = new ProjectRepository($this->pdo, $this->context);
        $grouped = [];
        foreach ($repo->listAll() as $project) {
            $cid = (string) ($project['clientId'] ?? '');
            if ($cid !== '') {
                $grouped[$cid][] = $project;
            }
        }
        return $grouped;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function websitesWithoutEnsure(string $clientId): array
    {
        $repo = new ProjectRepository($this->pdo, $this->context);
        return array_values(array_filter(
            $repo->listAll(),
            static fn (array $project): bool => ($project['clientId'] ?? null) === $clientId
        ));
    }

    private function status(string $status): string
    {
        return in_array($status, ['active', 'paused', 'churned'], true) ? $status : 'active';
    }

    private function cycle(string $cycle): string
    {
        return in_array($cycle, ['monthly', 'quarterly', 'annual'], true) ? $cycle : 'monthly';
    }

    private function retainer(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value) || (float) $value < 0) {
            throw new HttpException(422, 'validation_error', 'Retainer amount must be zero or greater.');
        }
        return round((float) $value, 2);
    }
}
