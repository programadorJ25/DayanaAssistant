<?php

namespace App\Services;

use App\Models\ConversationMessage;
use App\Models\ConversationSummary;
use App\Models\Memory;
use App\Models\MemoryEvent;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Memoria estructurada de largo plazo.
 *
 * Reglas que garantiza el código (no el modelo de IA):
 *  - cada recuerdo pertenece a un usuario y, opcionalmente, a un área
 *    (workspace) y un proyecto; solo se ve lo de las áreas autorizadas;
 *  - no se guardan contraseñas, llaves ni números de tarjeta o cuenta;
 *  - no hay duplicados exactos (huella del contenido) ni casi iguales
 *    (similitud de palabras);
 *  - toda corrección queda en memory_events;
 *  - olvidar vacía el contenido de verdad: no queda copia.
 */
class MemoryService
{
    public const CATEGORIES = [
        'preference',
        'decision',
        'fact',
        'client',
        'supplier',
        'project',
        'technical',
        'other',
    ];

    public const CATEGORY_LABELS = [
        'preference' => 'preferencia',
        'decision' => 'decisión',
        'fact' => 'dato',
        'client' => 'cliente',
        'supplier' => 'proveedor',
        'project' => 'proyecto',
        'technical' => 'técnico',
        'other' => 'otro',
    ];

    public function __construct(
        protected TaskService $tasks
    ) {}

    public function enabled(): bool
    {
        return (bool) config('assistant.memory.enabled', true);
    }

    // ------------------------------------------------------------
    // Guardar
    // ------------------------------------------------------------

    /**
     * @param array{content?:string,category?:string,subject?:?string,workspace?:?string,project?:?string,distinct?:bool} $data
     */
    public function remember(
        User $user,
        array $data,
        ?int $updateId = null,
        string $excerpt = ''
    ): array {
        $this->assertEnabled();

        $content = $this->cleanContent($data['content'] ?? '');
        $category = $this->cleanCategory($data['category'] ?? 'fact');
        $subject = $this->cleanSubject($data['subject'] ?? null);

        $this->assertSafe($content . ' ' . ($subject ?? ''));

        $workspace = $this->resolveWorkspace(
            $user,
            $data['workspace'] ?? null
        );

        $project = $this->resolveProject(
            $workspace,
            $data['project'] ?? null
        );

        $scope = $workspace?->id ?? 0;
        $hash = $this->hash($content);

        $existing = $this->findByHash($user, $scope, $hash);

        if ($existing) {
            return [
                'success' => true,
                'created' => false,
                'already_known' => true,
                'memory' => $this->format($existing, $user),
            ];
        }

        $max = (int) config('assistant.memory.max_active_per_user', 2000);

        $active = Memory::where('user_id', $user->id)
            ->where('status', Memory::STATUS_ACTIVE)
            ->count();

        if ($active >= $max) {
            throw new InvalidArgumentException(
                'La memoria alcanzó su límite de recuerdos activos. '
                    . 'Olvida algunos antes de guardar más.'
            );
        }

        if (!($data['distinct'] ?? false)) {
            $similar = $this->findSimilar(
                $user,
                $scope,
                $category,
                $content
            );

            if ($similar) {
                return [
                    'success' => false,
                    'similar_exists' => true,
                    'existing' => $this->format($similar, $user),
                    'hint' => 'Ya existe un recuerdo casi igual. '
                        . 'Si es una corrección usa update_memory con '
                        . 'ese ID. Si de verdad es un dato distinto, '
                        . 'vuelve a llamar con distinct=true.',
                ];
            }
        }

        try {
            $memory = DB::transaction(function () use (
                $user,
                $workspace,
                $project,
                $scope,
                $category,
                $subject,
                $content,
                $hash,
                $updateId,
                $excerpt
            ) {
                $memory = Memory::create([
                    'user_id' => $user->id,
                    'workspace_id' => $workspace?->id,
                    'workspace_scope' => $scope,
                    'project_id' => $project?->id,
                    'category' => $category,
                    'subject' => $subject,
                    'content' => $content,
                    'search_text' => $this->searchText(
                        $content,
                        $subject,
                        $project?->name
                    ),
                    'content_hash' => $hash,
                    'status' => Memory::STATUS_ACTIVE,
                    'source' => 'telegram',
                    'source_update_id' => $updateId,
                    'source_excerpt' => $excerpt !== ''
                        ? TextTools::truncate($excerpt, 500)
                        : null,
                    'last_source_update_id' => $updateId,
                    'version' => 1,
                ]);

                $this->event(
                    $memory,
                    'created',
                    null,
                    $content,
                    null,
                    $updateId
                );

                return $memory;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Otra ejecución guardó lo mismo al mismo tiempo.
            $existing = $this->findByHash($user, $scope, $hash);

            if ($existing) {
                return [
                    'success' => true,
                    'created' => false,
                    'already_known' => true,
                    'memory' => $this->format($existing, $user),
                ];
            }

            throw $e;
        }

        return [
            'success' => true,
            'created' => true,
            'memory' => $this->format($memory, $user),
        ];
    }

    // ------------------------------------------------------------
    // Consultar
    // ------------------------------------------------------------

    /**
     * @param array{query?:?string,workspace?:?string,project?:?string,category?:?string,limit?:?int} $filters
     */
    public function recall(User $user, array $filters = []): array
    {
        $this->assertEnabled();

        $limit = (int) ($filters['limit'] ?? 0);
        $limit = $limit > 0
            ? min($limit, 15)
            : max(1, (int) config(
                'assistant.memory.recall_max_items',
                8
            ));

        $query = $this->visibleQuery($user)
            ->with(['workspace', 'project']);

        $workspaceSlug = $filters['workspace'] ?? null;

        if ($workspaceSlug !== null && trim($workspaceSlug) !== '') {
            $workspace = $this->tasks->getWorkspace(
                $user,
                $workspaceSlug
            );

            $query->where('workspace_id', $workspace->id);
        }

        $category = $filters['category'] ?? null;

        if ($category !== null && trim($category) !== '') {
            $query->where(
                'category',
                $this->cleanCategory($category)
            );
        }

        $projectName = $filters['project'] ?? null;

        if ($projectName !== null && trim($projectName) !== '') {
            $projectIds = Project::query()
                ->whereIn('workspace_id', $this->workspaceIds($user))
                ->get(['id', 'name'])
                ->filter(fn($p) => mb_strtolower($p->name)
                    === mb_strtolower(trim($projectName)))
                ->pluck('id')
                ->all();

            $query->whereIn('project_id', $projectIds);
        }

        $text = trim((string) ($filters['query'] ?? ''));
        $keywords = $text !== ''
            ? TextTools::keywords($text, 8, 3)
            : [];

        if ($keywords !== []) {
            $query->where(function ($q) use ($keywords) {
                foreach ($keywords as $keyword) {
                    $q->orWhere('search_text', 'like', "%{$keyword}%");
                }
            });

            $found = $query->limit(150)->get();

            $memories = $found
                ->map(fn($m) => [$m, $this->score($m, $keywords)])
                ->filter(fn($pair) => $pair[1] >= 1)
                ->sortByDesc(fn($pair) => $pair[1])
                ->take($limit)
                ->map(fn($pair) => $pair[0])
                ->values();
        } else {
            $memories = $query
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->limit($limit)
                ->get();
        }

        $result = [
            'success' => true,
            'count' => $memories->count(),
            'memories' => $memories
                ->map(fn($m) => $this->format($m, $user))
                ->all(),
        ];

        if ($memories->isEmpty()) {
            $result['note'] = 'No hay recuerdos que coincidan. '
                . 'No inventes información.';
        }

        return $result;
    }

    /**
     * Recuerdos relevantes para un mensaje (contexto automático).
     * Siempre incluye hasta 3 preferencias vigentes y, además, los
     * recuerdos que comparten palabras clave con el mensaje.
     *
     * @return Collection<int,Memory>
     */
    public function relevantFor(
        User $user,
        string $message,
        ?int $workspaceId,
        int $limit
    ): Collection {
        if (!$this->enabled() || $limit < 1) {
            return collect();
        }

        $base = $this->visibleQuery($user)
            ->with(['workspace', 'project']);

        // Con una visita activa solo entra lo de esa área y lo general.
        if ($workspaceId !== null) {
            $base->where(function ($q) use ($workspaceId) {
                $q->where('workspace_scope', 0)
                    ->orWhere('workspace_id', $workspaceId);
            });
        }

        $preferences = (clone $base)
            ->where('category', 'preference')
            ->orderByDesc('updated_at')
            ->limit(3)
            ->get();

        $keywords = TextTools::keywords($message, 8, 4);
        $matches = collect();

        if ($keywords !== []) {
            $candidates = (clone $base)
                ->where(function ($q) use ($keywords) {
                    foreach ($keywords as $keyword) {
                        $q->orWhere(
                            'search_text',
                            'like',
                            "%{$keyword}%"
                        );
                    }
                })
                ->limit(150)
                ->get();

            $matches = $candidates
                ->map(fn($m) => [$m, $this->score($m, $keywords)])
                ->filter(fn($pair) => $pair[1] >= 1)
                ->sortByDesc(fn($pair) => $pair[1])
                ->map(fn($pair) => $pair[0]);
        }

        return $preferences
            ->concat($matches)
            ->unique('id')
            ->take($limit)
            ->values();
    }

    // ------------------------------------------------------------
    // Corregir
    // ------------------------------------------------------------

    public function update(
        User $user,
        int $memoryId,
        string $content,
        ?string $reason = null,
        ?int $updateId = null
    ): array {
        $this->assertEnabled();

        $memory = $this->findVisible($user, $memoryId);

        $content = $this->cleanContent($content);
        $this->assertSafe($content . ' ' . ($memory->subject ?? ''));

        $hash = $this->hash($content);

        // Misma información: no hay nada que cambiar (idempotente).
        if ($hash === $memory->content_hash) {
            return [
                'success' => true,
                'updated' => false,
                'unchanged' => true,
                'memory' => $this->format($memory, $user),
            ];
        }

        $duplicate = $this->findByHash(
            $user,
            $memory->workspace_scope,
            $hash
        );

        if ($duplicate && $duplicate->id !== $memory->id) {
            throw new InvalidArgumentException(
                "Ya existe una memoria idéntica (#{$duplicate->id}). "
                    . 'Usa esa o elimina la que sobra.'
            );
        }

        $reason = $reason !== null
            ? TextTools::truncate(
                TextTools::collapseWhitespace($reason),
                300
            )
            : null;

        DB::transaction(function () use (
            $memory,
            $content,
            $hash,
            $reason,
            $updateId
        ) {
            $previous = $memory->content;

            $memory->update([
                'content' => $content,
                'content_hash' => $hash,
                'search_text' => $this->searchText(
                    $content,
                    $memory->subject,
                    $memory->project?->name
                ),
                'version' => $memory->version + 1,
                'last_source_update_id' => $updateId,
            ]);

            $this->event(
                $memory,
                'updated',
                $previous,
                $content,
                $reason,
                $updateId
            );
        });

        return [
            'success' => true,
            'updated' => true,
            'memory' => $this->format($memory->fresh(), $user),
        ];
    }

    // ------------------------------------------------------------
    // Olvidar
    // ------------------------------------------------------------

    public function forget(
        User $user,
        int $memoryId,
        ?int $updateId = null
    ): array {
        $this->assertEnabled();

        $memory = Memory::where('user_id', $user->id)->find($memoryId);

        if (!$memory) {
            throw new InvalidArgumentException(
                "No encontré la memoria #{$memoryId}."
            );
        }

        if ($memory->status === Memory::STATUS_FORGOTTEN) {
            return [
                'success' => true,
                'forgotten' => false,
                'already_forgotten' => true,
                'id' => $memory->id,
            ];
        }

        // Debe ser una memoria visible para este usuario.
        $this->findVisible($user, $memoryId);

        // Antes de vaciar: qué texto y qué mensajes originaron el recuerdo.
        $forgottenText = trim($memory->subject . ' ' . $memory->content);
        $traceUpdateIds = $this->traceUpdateIds($memory, $updateId);

        DB::transaction(function () use (
            $memory,
            $updateId,
            $forgottenText,
            $traceUpdateIds
        ) {
            // Vaciar el contenido de verdad, también en el historial.
            MemoryEvent::where('memory_id', $memory->id)->update([
                'previous_content' => null,
                'new_content' => null,
                'reason' => null,
            ]);

            $memory->update([
                'content' => '',
                'subject' => null,
                'search_text' => null,
                'source_excerpt' => null,
                'content_hash' => hash(
                    'sha256',
                    'forgotten:' . $memory->id
                ),
                'status' => Memory::STATUS_FORGOTTEN,
                'forgotten_at' => now(),
                'last_source_update_id' => $updateId,
            ]);

            $this->event(
                $memory,
                'forgotten',
                null,
                null,
                null,
                $updateId
            );

            // Que no reaparezca desde el historial ni desde el resumen.
            $this->scrubConversationTraces(
                $memory->user_id,
                $forgottenText,
                $traceUpdateIds
            );
        });

        return [
            'success' => true,
            'forgotten' => true,
            'id' => $memory->id,
        ];
    }

    /**
     * Mensajes de Telegram que originaron o tocaron el recuerdo
     * (sin contar el mensaje que pide olvidarlo).
     *
     * @return int[]
     */
    protected function traceUpdateIds(Memory $memory, ?int $exceptUpdateId): array
    {
        $ids = MemoryEvent::where('memory_id', $memory->id)
            ->whereNotNull('source_update_id')
            ->pluck('source_update_id')
            ->all();

        $ids[] = $memory->source_update_id;
        $ids[] = $memory->last_source_update_id;

        return array_values(array_filter(
            array_unique($ids),
            fn($id) => $id !== null && (int) $id !== (int) $exceptUpdateId
        ));
    }

    /**
     * Borra las copias del dato olvidado fuera de la tabla de memorias:
     *  - los mensajes originales de la conversación se anonimizan;
     *  - el resumen persistente se descarta si pudo haberlo absorbido
     *    (conserva el cursor, así no se vuelve a resumir lo anterior).
     *
     * @param int[] $updateIds
     */
    protected function scrubConversationTraces(
        int $userId,
        string $forgottenText,
        array $updateIds
    ): void {
        $messageIds = [];

        if ($updateIds !== []) {
            $messages = ConversationMessage::where('user_id', $userId)
                ->whereIn('telegram_update_id', $updateIds);

            $messageIds = $messages->pluck('id')->all();

            $messages->update(['content' => '[eliminado por el usuario]']);
        }

        $summary = ConversationSummary::where('user_id', $userId)->first();

        if (!$summary || trim($summary->summary) === '') {
            return;
        }

        $absorbed = $messageIds !== []
            && max($messageIds) <= (int) $summary->up_to_message_id;

        if (!$absorbed) {
            $keywords = TextTools::keywords($forgottenText);
            $haystack = TextTools::normalize($summary->summary);

            if ($keywords !== []) {
                $found = count(array_filter(
                    $keywords,
                    fn($word) => str_contains($haystack, $word)
                ));

                $absorbed = ($found / count($keywords)) >= 0.5;
            }
        }

        if ($absorbed) {
            $summary->update(['summary' => '']);
        }
    }

    // ------------------------------------------------------------
    // Consultas internas
    // ------------------------------------------------------------

    /**
     * Recuerdos activos que el usuario puede ver: los generales y los
     * de sus áreas autorizadas y activas.
     */
    public function visibleQuery(User $user)
    {
        $workspaceIds = $this->workspaceIds($user);

        return Memory::query()
            ->where('user_id', $user->id)
            ->where('status', Memory::STATUS_ACTIVE)
            ->where(function ($q) use ($workspaceIds) {
                $q->where('workspace_scope', 0)
                    ->orWhereIn('workspace_id', $workspaceIds);
            });
    }

    protected function findVisible(User $user, int $id): Memory
    {
        $memory = $this->visibleQuery($user)
            ->with(['workspace', 'project'])
            ->find($id);

        if (!$memory) {
            throw new InvalidArgumentException(
                "No encontré la memoria #{$id}."
            );
        }

        return $memory;
    }

    /** @return array<int,int> */
    protected function workspaceIds(User $user): array
    {
        return $user->workspaces()
            ->where('is_active', true)
            ->pluck('workspaces.id')
            ->all();
    }

    protected function findByHash(
        User $user,
        int $scope,
        string $hash
    ): ?Memory {
        return Memory::query()
            ->where('user_id', $user->id)
            ->where('workspace_scope', $scope)
            ->where('content_hash', $hash)
            ->where('status', Memory::STATUS_ACTIVE)
            ->with(['workspace', 'project'])
            ->first();
    }

    protected function findSimilar(
        User $user,
        int $scope,
        string $category,
        string $content
    ): ?Memory {
        $threshold = (float) config(
            'assistant.memory.similarity_threshold',
            0.8
        );

        $tokens = TextTools::tokens($content, 1);

        $candidates = Memory::query()
            ->where('user_id', $user->id)
            ->where('workspace_scope', $scope)
            ->where('category', $category)
            ->where('status', Memory::STATUS_ACTIVE)
            ->with(['workspace', 'project'])
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        $best = null;
        $bestScore = 0.0;

        foreach ($candidates as $candidate) {
            $score = TextTools::jaccard(
                $tokens,
                TextTools::tokens($candidate->content, 1)
            );

            if ($score >= $threshold && $score > $bestScore) {
                $best = $candidate;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /**
     * @param array<int,string> $keywords
     */
    protected function score(Memory $memory, array $keywords): float
    {
        $subject = TextTools::normalize($memory->subject ?? '');
        $search = (string) $memory->search_text;

        $score = 0.0;

        foreach ($keywords as $keyword) {
            if ($subject !== '' && str_contains($subject, $keyword)) {
                $score += 3;
            }

            if (str_contains($search, $keyword)) {
                $score += 1;
            }
        }

        if ($score === 0.0) {
            return 0.0;
        }

        if (in_array(
            $memory->category,
            ['decision', 'client', 'supplier'],
            true
        )) {
            $score += 0.25;
        }

        if ($memory->updated_at?->greaterThan(now()->subDays(30))) {
            $score += 0.25;
        }

        return $score;
    }

    // ------------------------------------------------------------
    // Validación y formato
    // ------------------------------------------------------------

    protected function assertEnabled(): void
    {
        if (!$this->enabled()) {
            throw new InvalidArgumentException(
                'La memoria está deshabilitada.'
            );
        }
    }

    protected function assertSafe(string $text): void
    {
        $problem = SensitiveDataGuard::check($text);

        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }
    }

    protected function cleanContent(mixed $value): string
    {
        $content = TextTools::collapseWhitespace((string) $value);

        if (mb_strlen($content, 'UTF-8') < 3) {
            throw new InvalidArgumentException(
                'El contenido a recordar está vacío.'
            );
        }

        $max = (int) config('assistant.memory.content_max_chars', 600);

        if (mb_strlen($content, 'UTF-8') > $max) {
            throw new InvalidArgumentException(
                "El contenido supera {$max} caracteres. "
                    . 'Guárdalo de forma más breve.'
            );
        }

        return $content;
    }

    protected function cleanCategory(mixed $value): string
    {
        $category = strtolower(trim((string) $value));

        if (!in_array($category, self::CATEGORIES, true)) {
            throw new InvalidArgumentException(
                'Categoría no válida. Usa: '
                    . implode(', ', self::CATEGORIES) . '.'
            );
        }

        return $category;
    }

    protected function cleanSubject(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $subject = TextTools::truncate(
            TextTools::collapseWhitespace((string) $value),
            160
        );

        return $subject === '' ? null : $subject;
    }

    protected function resolveWorkspace(
        User $user,
        mixed $slug
    ): ?Workspace {
        if ($slug === null || trim((string) $slug) === '') {
            return null;
        }

        return $this->tasks->getWorkspace($user, (string) $slug);
    }

    protected function resolveProject(
        ?Workspace $workspace,
        mixed $name
    ): ?Project {
        if ($name === null || trim((string) $name) === '') {
            return null;
        }

        if (!$workspace) {
            throw new InvalidArgumentException(
                'Para asociar un proyecto indica también el área.'
            );
        }

        $wanted = mb_strtolower(trim((string) $name));

        $project = $workspace->projects()
            ->get()
            ->first(fn($p) => mb_strtolower($p->name) === $wanted);

        if (!$project) {
            throw new InvalidArgumentException(
                "No encontré el proyecto «{$name}» en el área "
                    . "{$workspace->slug}."
            );
        }

        return $project;
    }

    protected function hash(string $content): string
    {
        return hash('sha256', TextTools::normalize($content));
    }

    protected function searchText(
        string $content,
        ?string $subject,
        ?string $projectName
    ): string {
        return TextTools::normalize(
            trim($content . ' ' . ($subject ?? '') . ' '
                . ($projectName ?? ''))
        );
    }

    protected function event(
        Memory $memory,
        string $action,
        ?string $previous,
        ?string $new,
        ?string $reason,
        ?int $updateId
    ): void {
        MemoryEvent::create([
            'memory_id' => $memory->id,
            'user_id' => $memory->user_id,
            'action' => $action,
            'previous_content' => $previous,
            'new_content' => $new,
            'reason' => $reason,
            'source_update_id' => $updateId,
        ]);
    }

    public function format(Memory $memory, User $user): array
    {
        $memory->loadMissing(['workspace', 'project']);

        return [
            'id' => $memory->id,
            'workspace' => $memory->workspace?->slug,
            'project' => $memory->project?->name,
            'category' => $memory->category,
            'subject' => $memory->subject,
            'content' => $memory->content,
            'updated_at' => $memory->updated_at
                ?->copy()
                ->timezone($user->timezone)
                ->format('Y-m-d'),
        ];
    }
}
