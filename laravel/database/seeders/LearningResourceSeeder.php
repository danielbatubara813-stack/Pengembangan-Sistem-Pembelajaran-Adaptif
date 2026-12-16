<?php

namespace Database\Seeders;

use App\Models\Recommendation;
use Illuminate\Database\Seeder;

class LearningResourceSeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('seeders/data/learning_resources.csv');
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Dataset materi belajar tidak dapat dibuka.');
        }

        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") rewind($handle);

        $headers = fgetcsv($handle, null, ',', '"', '');
        if (! is_array($headers)) {
            fclose($handle);
            return;
        }
        $seenUrls = [];

        while (($values = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if (count($values) !== count($headers)) continue;
            $row = array_combine($headers, $values);
            if (! is_array($row)) continue;

            $url = trim((string) ($row['url'] ?? ''));
            $category = trim((string) ($row['category'] ?? ''));
            $status = trim((string) ($row['status'] ?? ''));
            if (! filter_var($url, FILTER_VALIDATE_URL) || $category === '') continue;
            if (str_contains(mb_strtolower($status), 'perlu diganti') || isset($seenUrls[$url])) continue;
            $seenUrls[$url] = true;

            $type = ($row['type'] ?? '') === 'video' ? 'video' : 'website';
            $title = trim((string) ($row['title'] ?? '')) ?: 'Materi belajar PHP';
            $host = (string) (parse_url($url, PHP_URL_HOST) ?: '');
            $videoId = $type === 'video' ? $this->youtubeId($url) : null;
            Recommendation::query()->updateOrCreate(
                ['url_hash' => hash('sha256', $url)],
                [
                    'topic' => $category,
                    'type' => $type,
                    'title' => mb_substr($title, 0, 255),
                    'description' => "Kategori: {$category}. Status dataset: ".($status ?: 'Belum diverifikasi.'),
                    'url' => $url,
                    'embed_video_url' => $videoId ? 'https://www.youtube-nocookie.com/embed/'.$videoId : null,
                    'publisher' => mb_substr(preg_replace('/^www\./i', '', $host) ?: 'Sumber belajar PHP', 0, 255),
                    'competency_id' => null,
                    'source_domain' => mb_substr($host, 0, 255),
                    'search_provider' => 'learning_dataset',
                    'search_query' => null,
                    'validation_status' => 'unverified',
                    'content_status' => 'relevant',
                    'embedding_status' => $type === 'video' ? 'not_checked' : 'not_applicable',
                    'match_score' => 0,
                    'match_reason' => null,
                    'resource_metadata' => [
                        'dataset_category' => $category,
                        'dataset_status' => $status,
                        'url_valid' => true,
                        'url_status' => 'not_checked',
                        'content_status' => 'relevant',
                        'video_id' => $videoId,
                    ],
                ],
            );
        }

        fclose($handle);
    }

    private function youtubeId(string $url): ?string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === 'youtu.be') return trim((string) ($parts['path'] ?? ''), '/') ?: null;
        if (str_ends_with($host, 'youtube.com')) {
            parse_str((string) ($parts['query'] ?? ''), $query);
            if (! empty($query['v'])) return (string) $query['v'];
        }

        return null;
    }
}
