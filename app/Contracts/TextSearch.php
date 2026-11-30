<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Illuminate\Database\Query\Builder;

/**
 * A typed search, matched the same way wherever Heptapod searches. Each entity names its searched fields once, as a
 * Postgres `text[]` expression with its bindings; every word (at most five) must match one of them. Both sides are
 * compared through heptapod_search_text() (case, accents, a leading URL scheme or `www.`, a trailing slash), by
 * position rather than LIKE, so `%`, `_` and `\` match literally. A word that is only a scheme or `www.` says nothing
 * and is dropped; a search of only such words is no search.
 *
 * A strict search matches a word anywhere inside a field. A similar one also matches a word of three or more characters
 * without `%`, `_` or `\` that is close to a word of a field: the trigram word_similarity() of at least
 * SimilarityThreshold. The command palette and the pickers always search similar words and rank them; list filters
 * search strictly and fall back to similar words only when nothing matched (ListFilters::similar()).
 */
final readonly class TextSearch
{
    /**
     * Lets one or two typos through in a word of eight or more characters ("dermarkltaden" is 0.56 to dermarktladen.de)
     * while a word sharing only a syllable with a name stays out ("shpo" is 0.4 to "acme shop"). The trigram extension's
     * own default is 0.6.
     */
    public const float SimilarityThreshold = 0.5;

    /** Shorter words match only inside a field: a trigram of one or two characters is mostly padding. */
    private const int SimilarWordLength = 3;

    private const int MaxWords = 5;

    /** What heptapod_search_text() removes before a word could still say something; keep the two in step. */
    private const string EmptyWord = '~^([a-z][a-z0-9+.-]*://)?(www\.)?/*$~i';

    /** @var list<string> */
    public array $words;

    public function __construct(string $search, public bool $similar = false)
    {
        $words = preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false) {
            throw new \LogicException('A search splits into words.');
        }
        $this->words = array_slice(array_values(array_filter($words, static fn (string $word): bool => preg_match(self::EmptyWord, $word) !== 1)), 0, self::MaxWords);
    }

    public function isEmpty(): bool
    {
        return $this->words === [];
    }

    /** The same words, matched strictly or with similar words too. */
    public function withSimilar(bool $similar): self
    {
        return clone ($this, ['similar' => $similar]);
    }

    /**
     * Keeps the rows where every word matches one of $fields.
     *
     * @param  array{0: literal-string, 1: list<mixed>}  $fields  a `text[]` SQL expression over the query's row and its bindings
     */
    public function where(Builder $query, array $fields): void
    {
        if ($this->isEmpty()) {
            return;
        }
        $hit = 'strpos(field.text, word) > 0'.($this->similar
            ? ' OR (length(word) >= '.self::SimilarWordLength." AND translate(word, '%_\\', '') = word AND word_similarity(word, field.text) >= ".self::SimilarityThreshold.')'
            : '');
        $query->whereRaw("NOT EXISTS (SELECT FROM unnest({$this->wordsSql()}) word WHERE NOT EXISTS (SELECT FROM {$this->fieldsSql($fields[0])} WHERE {$hit}))",
            [...$this->words, ...$fields[1]]);
    }

    /**
     * Best match first; the caller adds its own order after this one as the stable tie-break.
     *
     * @param  array{0: literal-string, 1: list<mixed>}  $fields  as for where()
     */
    public function orderByRank(Builder $query, array $fields): void
    {
        if (! $this->isEmpty()) {
            [$rank, $bindings] = $this->rank($fields);
            $query->orderByRaw($rank.' DESC', $bindings);
        }
    }

    /**
     * How well a row matches, higher is better: a field that is the whole search first, then every word equal to a
     * field, every word starting one, every word inside one, similar words; the weakest word sets that tier, and the
     * words' summed closeness orders within it.
     *
     * @param  array{0: literal-string, 1: list<mixed>}  $fields  as for where()
     * @return array{0: literal-string, 1: list<mixed>} a numeric SQL expression and its bindings
     */
    public function rank(array $fields): array
    {
        return [<<<SQL
            ((SELECT CASE WHEN bool_or(field.text = heptapod_search_text(?::text)) THEN 100 ELSE 0 END FROM {$this->fieldsSql($fields[0])})
            + (SELECT min(tier) * 10 + sum(closeness) FROM (
                SELECT max(CASE WHEN field.text = word THEN 3 WHEN starts_with(field.text, word) THEN 2 WHEN strpos(field.text, word) > 0 THEN 1 ELSE 0 END) AS tier,
                    coalesce(max(word_similarity(word, field.text)), 0) AS closeness
                FROM unnest({$this->wordsSql()}) word CROSS JOIN LATERAL {$this->fieldsSql($fields[0])} GROUP BY word) words))
            SQL, [implode(' ', $this->words), ...$fields[1], ...$this->words, ...$fields[1]]];
    }

    /**
     * The words, normalized like the fields.
     *
     * @return literal-string
     */
    private function wordsSql(): string
    {
        return 'ARRAY['.implode(', ', array_fill(0, count($this->words), 'heptapod_search_text(?::text)')).']::text[]';
    }

    /**
     * @param  literal-string  $fields
     * @return literal-string
     */
    private function fieldsSql(string $fields): string
    {
        return "(SELECT heptapod_search_text(value) AS text FROM unnest({$fields}) value) field";
    }
}
