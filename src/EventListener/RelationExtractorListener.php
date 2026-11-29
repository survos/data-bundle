<?php

declare(strict_types=1);

namespace Survos\DataBundle\EventListener;

use Survos\DataBundle\Service\RelationCollector;
use Survos\DataContracts\Metadata\ContentType;
use Survos\DataContracts\Path\DataPaths;
use Survos\DataContracts\Vocabulary\RelationBinding;
use Survos\ImportBundle\Event\ImportConvertFinishedEvent;
use Survos\NamesBundle\Dto\ParsedName;
use Survos\NamesBundle\Service\NameParser;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Filesystem\Filesystem;

/**
 * After normalization, materialise relation cores + edges for vocabularies flagged
 * #[VocabTerm(relation: true)] (creator strings expand to `per` or `org`): scan the item rows, parse each creator value into
 * a person or organization entity, and write <core>.jsonl + linkType.jsonl + link.jsonl for folio:ingest.
 *
 * Sibling of {@see VocabTermExtractorListener} (the term-set half). Edges run subject(entity)→object(item)
 * — a person or organization CREATES an object.
 *
 * With survos/names-bundle installed, its NameParser decides person or organization (a lone "Smith" is a person,
 * from the Census surname list); anything it leaves unknown falls back to PersonName's heuristic. The creator
 * strings are read in a first pass and parsed together, so the lexicon is queried per batch, not per row.
 */
#[AsEventListener(event: ImportConvertFinishedEvent::class)]
final class RelationExtractorListener
{
    public function __construct(
        private readonly DataPaths $dataPaths,
        private readonly Filesystem $fs = new Filesystem(),
        private readonly ?NameParser $nameParser = null,
    ) {
    }

    public function __invoke(ImportConvertFinishedEvent $event): void
    {
        $relations = RelationBinding::relations();
        if ([] === $relations) {
            return;
        }

        $normalizeDir = $this->dataPaths->stageDir($event->dataset, 'normalize');
        $jsonlPath = $normalizeDir.'/'.basename($event->jsonlPath);
        if (!is_file($jsonlPath) || 0 === filesize($jsonlPath)) {
            return;
        }

        // The item core being scanned (e.g. obj) is the OBJECT side of every edge.
        $itemCore = basename(basename($jsonlPath, '.gz'), '.jsonl');

        $collector = new RelationCollector($normalizeDir, classifier: null === $this->nameParser ? null : $this->classifier($this->nameParser));
        if (null !== $this->nameParser) {
            $names = [];
            foreach ($this->rows($jsonlPath) as $row) {
                foreach ($relations as $spec) {
                    if ($spec['personName']) {
                        foreach ($spec['sourceFields'] as $field) {
                            foreach ($this->scalars($row[$field] ?? null) as $value) {
                                $names[$value] = true;
                            }
                        }
                    }
                }
            }
            $collector->prime(array_map('strval', array_keys($names)));
        }

        foreach ($this->rows($jsonlPath) as $row) {
            $itemId = $row['id'] ?? null;
            if (!is_string($itemId) || '' === $itemId) {
                continue;
            }

            foreach ($relations as $entityCore => $spec) {
                foreach ($spec['sourceFields'] as $field) {
                    $values = $this->scalars($row[$field] ?? null);
                    if ([] !== $values) {
                        $collector->add($entityCore, $spec['linkType'], $spec['reverseCode'], $itemCore, $itemId, $values, $spec['personName'], $spec['contentType']);
                    }
                }
            }
        }

        // link.jsonl was streamed during the scan; finalize closes it and writes the entity cores +
        // linkType.jsonl (no-op when nothing was collected).
        $collector->finalize($this->fs);
    }

    /**
     * Item rows of a normalized core. compress.zlib:// reads gzipped AND plain files: normalized cores are
     * obj.jsonl.gz, and fgets() on raw gzip bytes decoded nothing, so every relation core (per, coll) and its
     * links once silently vanished from rebuilt folios.
     *
     * @return \Generator<array<string, mixed>>
     */
    private function rows(string $jsonlPath): \Generator
    {
        $fh = fopen('compress.zlib://'.$jsonlPath, 'r');
        if (false === $fh) {
            return;
        }
        try {
            while (($line = fgets($fh)) !== false) {
                $row = json_decode(trim($line), true);
                if (\is_array($row)) {
                    yield $row;
                }
            }
        } finally {
            fclose($fh);
        }
    }

    /** @return \Closure(list<string>): array<string, ?string> creator text => person, organization, or null (unknown) */
    private function classifier(NameParser $parser): \Closure
    {
        return static function (array $values) use ($parser): array {
            $kinds = [];
            foreach ($parser->parseMany($values) as $i => $parsed) {
                $kinds[$values[$i]] = match ($parsed->type) {
                    ParsedName::PERSON => ContentType::PERSON,
                    ParsedName::ORGANIZATION => ContentType::ORGANIZATION,
                    default => null,
                };
            }

            return $kinds;
        };
    }

    /**
     * Flatten a field that may be a string, a list of strings, or a list of {name,label,…} objects.
     *
     * @return list<string>
     */
    private function scalars(mixed $value): array
    {
        $out = [];
        foreach ((array) $value as $item) {
            if (\is_string($item)) {
                $s = trim($item);
                if ('' !== $s) {
                    $out[] = $s;
                }
            } elseif (\is_array($item)) {
                foreach (['name', 'label', 'value'] as $key) {
                    if (isset($item[$key]) && \is_string($item[$key]) && '' !== trim($item[$key])) {
                        $out[] = trim($item[$key]);
                        break;
                    }
                }
            }
        }

        return $out;
    }
}
