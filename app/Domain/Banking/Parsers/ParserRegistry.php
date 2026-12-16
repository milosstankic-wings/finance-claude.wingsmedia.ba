<?php

namespace App\Domain\Banking\Parsers;

/**
 * Registar parsera: prvi koji podržava tekst dobija posao. Redoslijed je od specifičnijeg ka opštijem.
 */
class ParserRegistry
{
    /** @var list<StatementParser> */
    private array $parsers = [];

    public static function default(): self
    {
        $registry = new self();
        $registry->register(new NlbPdfV1());
        $registry->register(new NlbPrometPdfV1());
        $registry->register(new NlbSarajevoPdfV1());
        $registry->register(new AsaPdfV1());
        $registry->register(new GenericEbankingCsv());

        return $registry;
    }

    public function register(StatementParser $parser): void
    {
        $this->parsers[] = $parser;
    }

    /** @param array<string, mixed> $meta */
    public function find(string $text, array $meta = []): ?StatementParser
    {
        foreach ($this->parsers as $parser) {
            if ($parser->supports($text, $meta)) {
                return $parser;
            }
        }

        return null;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(fn (StatementParser $p) => $p->name(), $this->parsers);
    }
}
