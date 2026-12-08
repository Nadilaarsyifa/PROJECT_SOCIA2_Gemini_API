<?php

namespace App\Services;

use App\Models\KnowledgeBase;
use Illuminate\Support\Collection;

class KnowledgeBaseRetriever
{
    public function retrieve(string $alert, ?string $detection = null): Collection
    {
        $stopWords = [
            'yang', 'dan', 'atau', 'dari', 'dengan', 'untuk',
            'pada', 'dalam', 'terdeteksi', 'terdapat', 'adalah',
            'this', 'that', 'with', 'from', 'have', 'has',
            'the', 'and', 'for', 'was', 'were', 'alert',
            'event', 'detected', 'activity', 'potential',
            'general', 'incident', 'security', 'system',
            'proses', 'melakukan', 'terhadap', 'secara',
            'melalui',
        ];

        $detectionText = $this->normalize($detection ?? '');

        $detectionKeywords = $this->extractKeywords(
            $detection ?? '',
            $stopWords
        );

        $alertKeywords = $this->extractKeywords(
            $alert,
            $stopWords
        );

        $eventId = $this->extractEventId($alert);

        if ($detectionKeywords->isEmpty()) {
            return collect();
        }

        // Ambil kandidat berdasarkan jenis insiden atau Event ID.
        $candidates = KnowledgeBase::query()
            ->where(function ($query) use ($detectionKeywords, $eventId) {
                if ($eventId !== null) {
                    $query->orWhere('event_id', $eventId);
                }

                foreach ($detectionKeywords as $keyword) {
                    $query->orWhere(
                        'incident_type',
                        'like',
                        "%{$keyword}%"
                    );
                }
            })
            ->get([
                'id_knowledge',
                'title',
                'category',
                'incident_type',
                'event_id',
                'content',
                'source',
            ]);

        return $candidates
            ->map(function ($reference) use (
                $detectionText,
                $detectionKeywords,
                $alertKeywords,
                $eventId
            ) {
                $title = $this->normalize($reference->title ?? '');

                $incidentType = $this->normalize(
                    $reference->incident_type ?? ''
                );

                $content = $this->normalize(
                    $reference->content ?? ''
                );

                $sopEventId = trim(
                    (string) ($reference->event_id ?? '')
                );

                $score = 0;

                // 1. Tolak SOP jika kedua Event ID tersedia tetapi berbeda.
                if (
                    $eventId !== null &&
                    $sopEventId !== '' &&
                    $eventId !== $sopEventId
                ) {
                    $reference->relevance_score = -100;

                    return $reference;
                }

                // 2. Hitung kecocokan jenis insiden.
                $incidentWords = collect(
                    explode(' ', $incidentType)
                );

                $matchedIncidentKeywords = $detectionKeywords
                    ->filter(fn ($keyword) =>
                        $incidentWords->contains($keyword)
                    )
                    ->count();

                $exactIncidentMatch = (
                    $detectionText !== '' &&
                    $incidentType === $detectionText
                );

                // Jenis insiden wajib memiliki kecocokan.
                if (
                    !$exactIncidentMatch &&
                    $matchedIncidentKeywords === 0
                ) {
                    $reference->relevance_score = -100;

                    return $reference;
                }

                if ($exactIncidentMatch) {
                    $score += 60;
                } elseif ($matchedIncidentKeywords >= 2) {
                    $score += 40;
                } else {
                    $score += 20;
                }

                // 3. Event ID menjadi nilai pendukung.
                if (
                    $eventId !== null &&
                    $sopEventId !== '' &&
                    $eventId === $sopEventId
                ) {
                    $score += 30;
                }

                // 4. Judul sebagai indikator pendukung.
                foreach ($detectionKeywords as $keyword) {
                    if (str_contains($title, $keyword)) {
                        $score += 2;
                    }
                }

                // 5. Konten sebagai indikator tambahan.
                foreach ($alertKeywords as $keyword) {
                    if (str_contains($content, $keyword)) {
                        $score += 0.25;
                    }
                }

                $reference->relevance_score = $score;

                return $reference;
            })
            ->filter(fn ($reference) =>
                $reference->relevance_score >= 20
            )
            ->sortByDesc('relevance_score')
            ->take(1)
            ->values();
    }

    private function extractEventId(string $alert): ?string
    {
        if (preg_match(
            '/^\s*\*{0,2}\s*Event\s*ID\s*(?:\*{0,2}\s*[:：]|[:：]\s*\*{0,2})\s*(\d+)/imu',
            $alert,
            $matches
        )) {
            return trim($matches[1]);
        }

        return null;
    }

    private function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);

        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    private function extractKeywords(
        string $text,
        array $stopWords
    ): Collection {
        $words = preg_split(
            '/[^\p{L}\p{N}]+/u',
            mb_strtolower($text),
            -1,
            PREG_SPLIT_NO_EMPTY
        );

        return collect($words)
            ->filter(fn ($word) => mb_strlen($word) >= 4)
            ->reject(fn ($word) => in_array($word, $stopWords, true))
            ->unique()
            ->values();
    }
}
