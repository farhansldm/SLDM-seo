<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\WorkspaceContext;
use App\Contracts\ProjectContract;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Uuid;
use App\Repositories\ClientRepository;
use App\Repositories\ProjectRepository;
use PDO;

final class ClientController
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function list(Request $request, array $params, mixed $context): Response
    {
        return Response::ok(['clients' => $this->repo($context)->listAll()]);
    }

    public function create(Request $request, array $params, mixed $context): Response
    {
        return Response::ok(['client' => $this->repo($context)->create($request->body())], 201);
    }

    public function update(Request $request, array $params, mixed $context): Response
    {
        return Response::ok(['client' => $this->repo($context)->update($this->id($params, 'clientId'), $request->body())]);
    }

    public function delete(Request $request, array $params, mixed $context): Response
    {
        $clientId = $this->id($params, 'clientId');
        $this->repo($context)->delete($clientId);
        return Response::ok(['deleted' => true, 'id' => $clientId]);
    }

    public function addContact(Request $request, array $params, mixed $context): Response
    {
        return Response::ok(['client' => $this->repo($context)->addContact($this->id($params, 'clientId'), $request->body())], 201);
    }

    public function deleteContact(Request $request, array $params, mixed $context): Response
    {
        return Response::ok(['client' => $this->repo($context)->deleteContact($this->id($params, 'clientId'), $this->id($params, 'contactId'))]);
    }

    public function addNote(Request $request, array $params, mixed $context): Response
    {
        $note = (string) ($request->body()['note'] ?? '');
        return Response::ok(['client' => $this->repo($context)->addNote($this->id($params, 'clientId'), $note)], 201);
    }

    public function deleteNote(Request $request, array $params, mixed $context): Response
    {
        return Response::ok(['client' => $this->repo($context)->deleteNote($this->id($params, 'clientId'), $this->id($params, 'noteId'))]);
    }

    public function assign(Request $request, array $params, mixed $context): Response
    {
        $userId = (string) ($request->body()['userId'] ?? '');
        return Response::ok(['client' => $this->repo($context)->assign($this->id($params, 'clientId'), $userId)]);
    }

    public function unassign(Request $request, array $params, mixed $context): Response
    {
        return Response::ok(['client' => $this->repo($context)->unassign($this->id($params, 'clientId'), $this->id($params, 'userId'))]);
    }

    public function team(Request $request, array $params, mixed $context): Response
    {
        return Response::ok(['users' => $this->repo($context)->teamMembers()]);
    }

    public function invite(Request $request, array $params, mixed $context): Response
    {
        return Response::ok($this->repo($context)->invite($request->body()), 201);
    }

    public function memberStatus(Request $request, array $params, mixed $context): Response
    {
        $active = $request->body()['isActive'] ?? null;
        if (!is_bool($active)) {
            throw new HttpException(422, 'validation_error', 'isActive must be boolean.');
        }
        $this->repo($context)->setMemberStatus($this->id($params, 'userId'), $active);
        return Response::ok(['updated' => true]);
    }

    public function websites(Request $request, array $params, mixed $context): Response
    {
        return Response::ok(['websites' => $this->repo($context)->websites($this->id($params, 'clientId'))]);
    }

    public function createWebsite(Request $request, array $params, mixed $context): Response
    {
        $ctx = $this->context($context);
        $clientId = $this->id($params, 'clientId');
        (new ClientRepository($this->pdo, $ctx))->findOrFail($clientId);
        $input = ProjectContract::validateCreate($request->body());
        $input['clientId'] = $clientId;
        $project = (new ProjectRepository($this->pdo, $ctx))->create($input);
        return Response::ok(['website' => $project, 'project' => $project], 201);
    }

    public function updateWebsite(Request $request, array $params, mixed $context): Response
    {
        $ctx = $this->context($context);
        $projectId = $this->id($params, 'websiteId');
        $input = ProjectContract::validateUpdate($request->body());
        $project = (new ProjectRepository($this->pdo, $ctx))->update($projectId, $input);
        return Response::ok(['website' => $project, 'project' => $project]);
    }

    public function deleteWebsite(Request $request, array $params, mixed $context): Response
    {
        $ctx = $this->context($context);
        $projectId = $this->id($params, 'websiteId');
        (new ProjectRepository($this->pdo, $ctx))->delete($projectId);
        return Response::ok(['deleted' => true, 'id' => $projectId]);
    }

    private function repo(mixed $context): ClientRepository
    {
        return new ClientRepository($this->pdo, $this->context($context));
    }

    private function context(mixed $context): WorkspaceContext
    {
        if (!$context instanceof WorkspaceContext) {
            throw new HttpException(401, 'unauthorized', 'Authentication required.');
        }
        return $context;
    }

    /**
     * @param array<string, string> $params
     */
    private function id(array $params, string $key): string
    {
        $value = (string) ($params[$key] ?? '');
        if (!Uuid::isValid($value)) {
            throw new HttpException(404, 'not_found', 'Record not found.');
        }
        return $value;
    }
}
