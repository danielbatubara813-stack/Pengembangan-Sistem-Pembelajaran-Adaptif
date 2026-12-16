<?php

namespace App\Services;

use App\Models\AssessmentCompetencyResult;
use App\Models\LearningCompetency;
use App\Models\Recommendation;
use App\Models\User;
use App\Models\UserLearningRecommendation;
use Illuminate\Support\Str;

class ContentBasedRecommendationService
{
    private const STOP_WORDS = [
        'dan', 'atau', 'yang', 'untuk', 'dengan', 'pada', 'dari', 'ke', 'di', 'dalam', 'cara',
        'belajar', 'php', 'the', 'a', 'an', 'to', 'of', 'and', 'in', 'with', 'for', 'using', 'how',
    ];

    /** @return array{resources: list<array<string, mixed>>, validationSummary: array<string, mixed>} */
    public function resourcesFor(
        array $competency,
        array $previousUrls = [],
        ?User $user = null,
        ?int $assessmentId = null,
        ?int $retestId = null,
        ?AssessmentCompetencyResult $competencyResult = null,
    ): array {
        $name = trim((string) ($competency['competencyName'] ?? $competency['name'] ?? $competency['topic'] ?? ''));
        if ($name === '') return $this->emptyResult('no_competency');

        $topic = TopicCatalog::normalize((string) ($competency['topic'] ?? 'Dasar PHP'));
        $objective = trim((string) ($competency['learningObjective'] ?? $competency['recommendationFocus'] ?? TopicCatalog::focus($topic)));
        $key = trim((string) ($competency['competencyKey'] ?? Str::slug($topic.'-'.$name)));
        $competencyModel = LearningCompetency::query()->firstOrCreate(
            ['competency_key' => $key],
            [
                'topic' => $topic,
                'name' => $name,
                'learning_objective' => $objective,
                'description' => $competency['summary'] ?? null,
                'example_code' => $competency['exampleCode'] ?? null,
                'practice_prompt' => $competency['practicePrompt'] ?? null,
            ],
        );

        $previousUrls = array_values(array_unique(array_filter($previousUrls, 'is_string')));
        if ($user && $retestId) {
            $history = UserLearningRecommendation::query()
                ->where('user_id', $user->getKey())
                ->whereHas('competencyResult', fn ($query) => $query->where('competency_id', $competencyModel->getKey()))
                ->where(function ($query) use ($retestId) {
                    $query->whereNull('retest_id')->orWhere('retest_id', '!=', $retestId);
                });
            $previousUrls = array_values(array_unique(array_merge(
                $previousUrls,
                (clone $history)->with('recommendation')->get()
                    ->map(fn (UserLearningRecommendation $item) => $item->recommendation?->url)
                    ->filter(fn ($url) => is_string($url) && $url !== '')
                    ->all(),
            )));
            (clone $history)->where('status', 'active')->update(['status' => 'superseded']);
        }

        $records = Recommendation::query()
            ->where('search_provider', 'learning_dataset')
            ->where('content_status', 'relevant')
            ->whereNotIn('url', $previousUrls)
            ->get();
        if ($records->isEmpty()) return $this->emptyResult('dataset_empty');

        $queryText = implode(' ', array_filter([
            $name,
            $topic,
            $this->topicAliases($topic),
            TopicCatalog::focus($topic),
            $objective,
            (string) ($competency['summary'] ?? ''),
            (string) ($competency['recommendationFocus'] ?? ''),
        ]));
        $documents = $records->mapWithKeys(function (Recommendation $record) {
            $metadata = $record->resource_metadata ?? [];
            $category = (string) ($metadata['dataset_category'] ?? $record->topic);
            return [$record->getKey() => $this->tokens(implode(' ', [$category, $record->title, $record->description]))];
        });
        $documentFrequency = [];
        foreach ($documents as $tokens) {
            foreach (array_unique($tokens) as $term) {
                $documentFrequency[$term] = ($documentFrequency[$term] ?? 0) + 1;
            }
        }

        $documentCount = $records->count();
        $queryVector = $this->vector($queryText, $documentFrequency, $documentCount);
        $ranked = $records->map(function (Recommendation $record) use ($documents, $documentFrequency, $documentCount, $queryVector, $name, $topic) {
            $metadata = $record->resource_metadata ?? [];
            $category = (string) ($metadata['dataset_category'] ?? $record->topic);
            $documentVector = $this->weightedVector($documents[$record->getKey()] ?? [], $documentFrequency, $documentCount);
            $similarity = $this->cosine($queryVector, $documentVector);
            $categoryMatch = $this->hasSharedToken($queryVector, $this->tokens($category));
            $score = (int) round(min(100, $similarity * 100 + ($categoryMatch ? 12 : 0)));

            return [
                'record' => $record,
                'score' => $score,
                'reason' => "Dipilih dengan Content-Based Filtering: kecocokan topik {$topic}, kompetensi {$name}, dan tujuan belajar.",
                'category' => $category,
            ];
        })
            ->filter(fn (array $item) => $item['score'] > 0)
            ->sortByDesc('score')
            ->values();

        $selected = collect();
        foreach (['video', 'website'] as $type) {
            $candidate = $ranked->first(fn (array $item) => $item['record']->type === $type);
            if ($candidate) $selected->push($candidate);
        }
        foreach ($ranked as $candidate) {
            if ($selected->contains(fn (array $item) => $item['record']->is($candidate['record']))) continue;
            $selected->push($candidate);
            if ($selected->count() >= 4) break;
        }

        $resources = $selected->map(function (array $item) use ($competency, $competencyModel, $user, $assessmentId, $retestId, $competencyResult, $topic, $name, $objective) {
            /** @var Recommendation $record */
            $record = $item['record'];
            $record->forceFill(['match_score' => $item['score'], 'match_reason' => $item['reason']])->save();

            if ($user) {
                UserLearningRecommendation::query()->updateOrCreate(
                    [
                        'user_id' => $user->getKey(),
                        'recommendation_id' => $record->getKey(),
                        'assessment_id' => $assessmentId,
                        'retest_id' => $retestId,
                    ],
                    [
                        'competency_result_id' => $competencyResult?->getKey(),
                        'status' => 'active',
                        'recommended_at' => now(),
                    ],
                );
            }

            return [
                'id' => 'resource:'.Str::slug((string) ($competency['competencyKey'] ?? $competencyModel->competency_key)).':'.$record->getKey(),
                'topic' => $topic,
                'type' => $record->type,
                'title' => $record->title,
                'url' => $record->url,
                'description' => $record->description,
                'embedVideoUrl' => $record->embed_video_url,
                'publisher' => $record->publisher,
                'estimatedMinutes' => $record->estimated_minutes,
                'linkKind' => 'direct',
                'validationStatus' => $record->validation_status,
                'contentStatus' => 'relevant',
                'embeddingStatus' => $record->embedding_status,
                'matchScore' => $item['score'],
                'reason' => $item['reason'],
                'sourceDomain' => $record->source_domain,
                'validation' => [
                    'urlValid' => true,
                    'pageReachable' => null,
                    'contentRelevant' => true,
                    'videoPlayable' => null,
                    'httpStatus' => null,
                ],
                'competencyKey' => $competency['competencyKey'] ?? $competencyModel->competency_key,
                'competencyName' => $name,
                'learningObjective' => $objective,
                'exampleCode' => $competency['exampleCode'] ?? null,
                'practicePrompt' => $competency['practicePrompt'] ?? null,
                'gap' => [
                    'topic' => $topic,
                    'score' => (int) ($competency['score'] ?? 0),
                    'priority' => $competency['priority'] ?? 'Sedang',
                    'recommendationFocus' => $competency['recommendationFocus'] ?? $objective,
                ],
            ];
        })->all();

        return [
            'resources' => $resources,
            'validationSummary' => [
                'status' => $resources === [] ? 'no_matching_resources' : 'found',
                'algorithm' => 'content_based_filtering_tfidf_cosine',
                'candidateCount' => $records->count(),
                'acceptedCount' => count($resources),
                'rejected' => [],
            ],
        ];
    }

    private function vector(string $text, array $documentFrequency, int $documentCount): array
    {
        return $this->weightedVector($this->tokens($text), $documentFrequency, $documentCount);
    }

    private function weightedVector(array $tokens, array $documentFrequency, int $documentCount): array
    {
        $termFrequency = array_count_values($tokens);
        $documentCount = max(1, $documentCount);
        $vector = [];

        foreach ($termFrequency as $term => $count) {
            $frequency = $documentFrequency[$term] ?? 0;
            $vector[$term] = (1 + log($count)) * (log(1 + $documentCount / (1 + $frequency)));
        }

        return $vector;
    }

    private function cosine(array $left, array $right): float
    {
        if ($left === [] || $right === []) return 0.0;
        $dot = 0.0;
        foreach ($left as $term => $weight) $dot += $weight * ($right[$term] ?? 0);
        $leftNorm = sqrt(array_sum(array_map(fn ($weight) => $weight ** 2, $left)));
        $rightNorm = sqrt(array_sum(array_map(fn ($weight) => $weight ** 2, $right)));
        return $leftNorm > 0 && $rightNorm > 0 ? $dot / ($leftNorm * $rightNorm) : 0.0;
    }

    private function tokens(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]{2,}/u', mb_strtolower($text), $matches);
        return array_values(array_diff($matches[0] ?? [], self::STOP_WORDS));
    }

    private function hasSharedToken(array $vector, array $tokens): bool
    {
        return array_intersect(array_keys($vector), $tokens) !== [];
    }

    private function topicAliases(string $topic): string
    {
        return match ($topic) {
            'Dasar PHP', 'Variabel dan Tipe Data', 'Operator', 'String' => 'sintaks dasar variabel tipe data operator string output',
            'Conditional' => 'percabangan seleksi kondisi if else switch match',
            'Looping' => 'perulangan for foreach while iterasi generator',
            'Array' => 'array foreach indexed associative multidimensional',
            'Function' => 'fungsi function parameter return closure arrow callable',
            'CRUD' => 'form superglobal HTTP request session cookie POST GET',
            'Database / MySQL' => 'database SQL MySQL PDO query prepared statement',
            'Object Oriented Programming / OOP' => 'OOP class inheritance interface trait namespace design pattern SOLID',
            'Error Handling' => 'error exception logging keamanan password upload',
            default => $topic,
        };
    }

    private function emptyResult(string $status): array
    {
        return ['resources' => [], 'validationSummary' => [
            'status' => $status,
            'algorithm' => 'content_based_filtering_tfidf_cosine',
            'candidateCount' => 0,
            'acceptedCount' => 0,
            'rejected' => [],
        ]];
    }
}
