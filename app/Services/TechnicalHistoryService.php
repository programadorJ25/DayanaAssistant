<?php

namespace App\Services;

use App\Models\FieldMeasurement;
use App\Models\FieldNote;
use App\Models\ServiceVisit;
use App\Models\Station;
use App\Models\User;

/**
 * Memoria técnica: consulta, SIN duplicar datos, lo que ya existe en
 * visitas, notas de campo y mediciones. Solo lee las áreas autorizadas
 * del usuario.
 *
 * Nota: los términos de búsqueda se normalizan (sin acentos). En MySQL
 * con la colación predeterminada de Laravel (utf8mb4_unicode_ci) la
 * comparación ya ignora acentos y mayúsculas.
 */
class TechnicalHistoryService
{
    /** @return array<int,int> */
    protected function workspaceIds(User $user): array
    {
        return $user->workspaces()
            ->where('is_active', true)
            ->pluck('workspaces.id')
            ->all();
    }

    protected function visitQuery(User $user)
    {
        $ids = $this->workspaceIds($user);

        return ServiceVisit::query()
            ->where('user_id', $user->id)
            ->whereHas(
                'station',
                fn($q) => $q->whereIn('workspace_id', $ids)
            );
    }

    /**
     * Búsqueda para la herramienta de IA.
     *
     * @param array{query?:?string,station?:?string,workspace?:?string,limit?:?int} $filters
     */
    public function search(User $user, array $filters = []): array
    {
        $limit = (int) ($filters['limit'] ?? 0);
        $limit = $limit > 0 ? min($limit, 6) : 4;

        $stationTerm = trim((string) ($filters['station'] ?? ''));
        $workspace = strtolower(trim((string) ($filters['workspace'] ?? '')));
        $keywords = TextTools::keywords(
            (string) ($filters['query'] ?? ''),
            6,
            3
        );

        $query = $this->visitQuery($user)->with('station.workspace');

        if ($workspace !== '') {
            $query->whereHas(
                'station.workspace',
                fn($q) => $q->where('slug', $workspace)
            );
        }

        if ($stationTerm !== '') {
            $like = '%' . $this->escapeLike($stationTerm) . '%';

            $query->whereHas('station', function ($q) use ($like) {
                $q->where(function ($w) use ($like) {
                    $w->where('name', 'like', $like)
                        ->orWhere('client_name', 'like', $like);
                });
            });
        }

        if ($keywords !== []) {
            $query->where(function ($q) use ($keywords) {
                foreach ($keywords as $keyword) {
                    $like = "%{$keyword}%";

                    $q->orWhere('title', 'like', $like)
                        ->orWhere('job_reference', 'like', $like)
                        ->orWhere('summary', 'like', $like)
                        ->orWhereHas(
                            'station',
                            fn($s) => $s
                                ->where('name', 'like', $like)
                                ->orWhere('client_name', 'like', $like)
                                ->orWhere('city', 'like', $like)
                        )
                        ->orWhereHas(
                            'notes',
                            fn($n) => $n
                                ->where('content', 'like', $like)
                                ->orWhere('equipment', 'like', $like)
                        )
                        ->orWhereHas(
                            'measurements',
                            fn($m) => $m
                                ->where('equipment', 'like', $like)
                                ->orWhere('parameter', 'like', $like)
                                ->orWhere('observations', 'like', $like)
                        );
                }
            });
        }

        $visits = $query
            ->orderByDesc('started_at')
            ->limit($limit)
            ->get();

        $data = $visits
            ->map(fn($visit) => $this->visitDetail($visit, $keywords))
            ->all();

        $result = [
            'success' => true,
            'count' => count($data),
            'visits' => $data,
        ];

        if ($data === []) {
            $result['note'] = 'No hay servicios anteriores que '
                . 'coincidan. No inventes información.';
        } else {
            $result['note'] = 'Resumen parcial. Para el detalle '
                . 'completo usa get_field_report con el visit_id.';
        }

        return $result;
    }

    /**
     * Líneas breves para el contexto automático: si el mensaje
     * menciona una estación o cliente conocido, se muestran sus
     * últimas visitas.
     *
     * @return array<int,string>
     */
    public function contextLines(
        User $user,
        string $message,
        int $maxLines = 3
    ): array {
        $normalized = ' ' . TextTools::normalize($message) . ' ';

        if (trim($normalized) === '') {
            return [];
        }

        $stations = Station::query()
            ->whereIn('workspace_id', $this->workspaceIds($user))
            ->where('is_active', true)
            ->get(['id', 'name', 'client_name']);

        $matched = $stations->filter(function ($station) use ($normalized) {
            foreach ([$station->name, $station->client_name] as $label) {
                $label = TextTools::normalize((string) $label);

                if (
                    strlen($label) >= 4 &&
                    str_contains($normalized, ' ' . $label . ' ')
                ) {
                    return true;
                }
            }

            return false;
        })->take(2);

        $lines = [];

        foreach ($matched as $station) {
            $visits = $this->visitQuery($user)
                ->where('station_id', $station->id)
                ->withCount(['notes', 'measurements'])
                ->orderByDesc('started_at')
                ->limit(2)
                ->get();

            foreach ($visits as $visit) {
                $lines[] = $this->contextLine($station, $visit);

                if (count($lines) >= $maxLines) {
                    return $lines;
                }
            }
        }

        return $lines;
    }

    protected function contextLine(
        Station $station,
        ServiceVisit $visit
    ): string {
        $client = $station->client_name
            ? " ({$station->client_name})"
            : '';

        $label = $visit->title
            ?: ($visit->job_reference ?: 'sin título');

        $line = "- {$station->name}{$client}: visita #{$visit->id} del "
            . $this->date($visit) . " — {$label}; "
            . "{$visit->notes_count} notas, "
            . "{$visit->measurements_count} mediciones.";

        $last = FieldNote::where('service_visit_id', $visit->id)
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->first();

        if ($last) {
            $line .= ' Última nota: ' . TextTools::truncate(
                TextTools::collapseWhitespace($last->content),
                120
            );
        }

        return $line;
    }

    /**
     * @param array<int,string> $keywords
     */
    protected function visitDetail(
        ServiceVisit $visit,
        array $keywords
    ): array {
        $notes = FieldNote::where('service_visit_id', $visit->id);
        $measurements = FieldMeasurement::where(
            'service_visit_id',
            $visit->id
        );

        if ($keywords !== []) {
            $notes->where(function ($q) use ($keywords) {
                foreach ($keywords as $keyword) {
                    $q->orWhere('content', 'like', "%{$keyword}%")
                        ->orWhere('equipment', 'like', "%{$keyword}%");
                }
            });

            $measurements->where(function ($q) use ($keywords) {
                foreach ($keywords as $keyword) {
                    $q->orWhere('equipment', 'like', "%{$keyword}%")
                        ->orWhere('parameter', 'like', "%{$keyword}%")
                        ->orWhere('observations', 'like', "%{$keyword}%");
                }
            });
        }

        return [
            'visit_id' => $visit->id,
            'station' => $visit->station->name,
            'client' => $visit->station->client_name,
            'workspace' => $visit->station->workspace->slug,
            'date' => $this->date($visit),
            'status' => $visit->status,
            'title' => $visit->title,
            'job_reference' => $visit->job_reference,
            'summary' => $visit->summary
                ? TextTools::truncate($visit->summary, 300)
                : null,
            'notes' => $notes
                ->orderByDesc('recorded_at')
                ->limit(4)
                ->get()
                ->map(fn($n) => [
                    'type' => $n->type,
                    'equipment' => $n->equipment,
                    'content' => TextTools::truncate($n->content, 220),
                ])
                ->all(),
            'measurements' => $measurements
                ->orderByDesc('recorded_at')
                ->limit(4)
                ->get()
                ->map(fn($m) => [
                    'equipment' => $m->equipment,
                    'parameter' => $m->parameter,
                    'value' => rtrim(
                        rtrim((string) $m->value, '0'),
                        '.'
                    ),
                    'unit' => $m->unit,
                    'phase' => $m->phase,
                ])
                ->all(),
        ];
    }

    protected function date(ServiceVisit $visit): string
    {
        return $visit->started_at
            ->copy()
            ->timezone($visit->timezone)
            ->format('Y-m-d');
    }

    protected function escapeLike(string $value): string
    {
        return addcslashes($value, '%_\\');
    }
}
