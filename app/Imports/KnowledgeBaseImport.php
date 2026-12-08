<?php

namespace App\Imports;

use App\Models\KnowledgeBase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Events\BeforeImport;

class KnowledgeBaseImport implements ToCollection, WithHeadingRow, SkipsEmptyRows, WithEvents
{
    public int $imported = 0;

    /** @var array<int, string> */
    private array $expectedHeaders = [
        'title',
        'category',
        'incident_type',
        'event_id',
        'content',
        'source',
    ];

    public function headingRow(): int
    {
        return 1;
    }

    public function registerEvents(): array
    {
        return [
            BeforeImport::class => function (BeforeImport $event) {
                $worksheet = $event->getReader()->getActiveSheet();
                $rawHeaders = $worksheet->rangeToArray(
                    'A1:' . $worksheet->getHighestColumn() . '1',
                    null,
                    true,
                    false
                )[0] ?? [];

                $headers = array_values(array_map(
                    static fn ($header) => strtolower(trim((string) $header)),
                    $rawHeaders
                ));

                if ($headers !== $this->expectedHeaders) {
                    throw ValidationException::withMessages([
                        'file' => 'Urutan atau nama kolom Excel tidak sesuai template. Urutan wajib: '
                            . implode(', ', $this->expectedHeaders) . '.',
                    ]);
                }
            },
        ];
    }

    public function collection(Collection $rows): void
    {
        $validRows = [];
        $errors = [];

        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2;

            $data = [
                'title' => trim((string) ($row['title'] ?? '')),
                'category' => trim((string) ($row['category'] ?? '')),
                'incident_type' => trim((string) ($row['incident_type'] ?? '')),
                'event_id' => trim((string) ($row['event_id'] ?? '')),
                'content' => trim((string) ($row['content'] ?? '')),
                'source' => trim((string) ($row['source'] ?? '')),
            ];

            $validator = Validator::make($data, [
                'title' => ['required', 'string', 'max:255'],
                'category' => ['nullable', 'string', 'max:255'],
                'incident_type' => ['required', 'string', 'max:255'],
                'event_id' => ['nullable', 'string', 'max:50'],
                'content' => ['required', 'string'],
                'source' => ['nullable', 'string', 'max:255'],
            ], [
                'title.required' => 'Kolom title wajib diisi.',
                'title.max' => 'Kolom title maksimal 255 karakter.',
                'incident_type.required' => 'Kolom incident_type wajib diisi.',
                'incident_type.max' => 'Kolom incident_type maksimal 255 karakter.',
                'event_id.max' => 'Kolom event_id maksimal 50 karakter.',
                'content.required' => 'Kolom content wajib diisi.',
                'category.max' => 'Kolom category maksimal 255 karakter.',
                'source.max' => 'Kolom source maksimal 255 karakter.',
            ]);

            if ($validator->fails()) {
                $errors[] = "Baris {$rowNumber}: "
                    . $validator->errors()->first();

                continue;
            }

            $data['category'] = $data['category'] !== ''
                ? $data['category']
                : null;

            $data['event_id'] = $data['event_id'] !== ''
                ? $data['event_id']
                : null;

            $data['source'] = $data['source'] !== ''
                ? $data['source']
                : null;

            $validRows[] = $data;
        }

        if (!empty($errors)) {
            throw ValidationException::withMessages([
                'file' => implode(' ', $errors),
            ]);
        }

        if (empty($validRows)) {
            throw ValidationException::withMessages([
                'file' => 'File Excel belum memiliki data referensi yang valid.',
            ]);
        }

        foreach ($validRows as $data) {
            KnowledgeBase::create($data);
            $this->imported++;
        }
    }
}