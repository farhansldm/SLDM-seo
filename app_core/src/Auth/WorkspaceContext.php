<?php

declare(strict_types=1);

namespace App\Auth;

final readonly class WorkspaceContext
{
    public const VALID_ROLES = ['admin', 'seo_lead', 'analyst', 'content_writer'];

    public function __construct(
        public string $userId,
        public string $workspaceId,
        public string $role,
        public string $email = '',
        public string $fullName = '',
    ) {
        if ($this->userId === '' || $this->workspaceId === '') {
            throw new \InvalidArgumentException('WorkspaceContext requires non-empty userId and workspaceId.');
        }
        if (!in_array($this->role, self::VALID_ROLES, true)) {
            throw new \InvalidArgumentException('Invalid workspace role: ' . $this->role);
        }
    }
}
