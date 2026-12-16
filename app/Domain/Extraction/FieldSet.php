<?php

namespace App\Domain\Extraction;

use App\Models\Document;
use App\Models\ExtractedField;
use Illuminate\Support\Facades\DB;

/** Skup polja jednog dokumenta. Za isto ime zadržava se polje s većom pouzdanošću. */
final class FieldSet
{
    /** @var array<string, Field> */
    private array $fields = [];

    /** @var list<string> upozorenja za korisnika, npr. organizacija kao sopstveni dobavljač */
    public array $warnings = [];

    public function add(Field $field): self
    {
        $existing = $this->fields[$field->name] ?? null;
        if ($existing === null || $field->confidence > $existing->confidence || ($existing->value === null && $field->value !== null)) {
            $this->fields[$field->name] = $field;
        }

        return $this;
    }

    public function merge(FieldSet $other): self
    {
        foreach ($other->all() as $f) {
            $this->add($f);
        }
        $this->warnings = array_values(array_unique(array_merge($this->warnings, $other->warnings)));

        return $this;
    }

    public function get(string $name): ?Field
    {
        return $this->fields[$name] ?? null;
    }

    public function value(string $name): ?string
    {
        return $this->fields[$name]->value ?? null;
    }

    public function has(string $name): bool
    {
        return isset($this->fields[$name]) && $this->fields[$name]->value !== null;
    }

    /** @return array<string, Field> */
    public function all(): array
    {
        return $this->fields;
    }

    /** Upisuje polja u bazu; nepotvrđena polja istog izvora se zamjenjuju, potvrđena (ručna) ostaju. */
    public function persist(Document $document): void
    {
        DB::transaction(function () use ($document) {
            $sources = array_values(array_unique(array_map(fn (Field $f) => $f->source, $this->fields)));
            if ($sources !== []) {
                $document->fields()->where('confirmed', false)->whereIn('source', $sources)->delete();
            }
            foreach ($this->fields as $f) {
                if ($f->value === null) {
                    continue; // nepoznato ostaje prazno, ne upisuje se izmišljena vrijednost
                }
                ExtractedField::create([
                    'document_id' => $document->id,
                    'field' => $f->name,
                    'value' => $f->value,
                    'confidence' => round($f->confidence, 4),
                    'page_no' => $f->pageNo,
                    'bbox' => $f->bbox,
                    'source' => $f->source,
                ]);
            }
        });
    }
}
