<?php

declare(strict_types=1);

/**
 * Copyright (c) 2020-2026 guanguans<ityaozm@gmail.com>
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 *
 * @see https://github.com/guanguans/laravel-soar
 */

namespace Guanguans\LaravelSoar;

use Guanguans\LaravelSoar\Facades\Soar;
use Guanguans\LaravelSoar\Listeners\OutputScoresListener;
use Guanguans\LaravelSoar\Middleware\OutputScoresMiddleware;
use Guanguans\LaravelSoar\Support\Utils;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Application;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpFoundation\Response;
use function Guanguans\LaravelSoar\Support\human_milliseconds;

class Bootstrapper
{
    private bool $booted = false;
    private static Collection $queries;
    private static Collection $scores;

    public function __construct(private readonly Application $application)
    {
        self::$queries = collect();
        self::$scores = collect();
    }

    /**
     * @api
     *
     * @throws \Illuminate\Contracts\Container\BindingResolutionException
     */
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->booted = true;
        $this->logQueries();
        $this->registerOutputter();
    }

    /**
     * @throws \Illuminate\Contracts\Container\BindingResolutionException
     */
    public function outputScores(CommandFinished|Response $outputter): Collection
    {
        return $this->application->make(OutputManager::class)->output($this->getScores(), $outputter);
    }

    private function logQueries(): void
    {
        Event::listen(QueryExecuted::class, static function (QueryExecuted $queryExecuted): void {
            if (
                self::$queries->has($queryExecuted->sql)
                || Utils::isExceptQuery($queryExecuted->sql)
                || Utils::isExceptQuery($rawSql = $queryExecuted->toRawSql())
            ) {
                return;
            }

            self::$queries->put($queryExecuted->sql, [
                'sql' => $rawSql,
                'time' => human_milliseconds($queryExecuted->time),
                'connection' => $queryExecuted->connectionName,
                'driver' => $queryExecuted->connection->getDriverName(),
                'backtraces' => Utils::backtraces(),
            ]);
        });
    }

    /**
     * @see \Illuminate\Console\Events\CommandFinished
     * @see \Illuminate\Foundation\Events\Terminating
     * @see \Illuminate\Foundation\Http\Events\RequestHandled
     *
     * @throws \Illuminate\Contracts\Container\BindingResolutionException
     */
    private function registerOutputter(): void
    {
        Event::listen(CommandFinished::class, OutputScoresListener::class);
        $this->application->make(Kernel::class)->prependMiddleware(OutputScoresMiddleware::class);
    }

    private function getScores(): Collection
    {
        return self::$scores = self::$scores->whenEmpty(fn (): Collection => $this->toScores());
    }

    private function toScores(): Collection
    {
        return self::$queries->whenNotEmpty(
            fn (Collection $queries): Collection => collect(Soar::arrayScores($queries->pluck('sql')->all()))
                ->sortBy(['Score', 'Fingerprint'])
                ->map(fn (array $score): array => $this->hydrateScore($score))
                ->values()
        );
    }

    /**
     * @param array<string, mixed> $score
     *
     * @return array<string, mixed>
     */
    private function hydrateScore(array $score): array
    {
        $query = $this->matchQuery($score);

        return [
            'Summary' => \sprintf(
                '[%s|%d分|%s|%s]',
                $star = Utils::star($score['Score']),
                $score['Score'],
                $query['time'],
                $query['sql']
            ),
            'Basic' => [
                'Sample' => $query['sql'],
                'Score' => $score['Score'],
                'Star' => $star,
                'Time' => $query['time'],
                'Connection' => $query['connection'],
                'Driver' => $query['driver'],
                'Tables' => (array) $score['Tables'],
            ],
            'HeuristicRules' => (array) $score['HeuristicRules'],
            'IndexRules' => (array) $score['IndexRules'],
            'Explain' => Utils::sanitizeExplain($score['Explain']),
            'Backtraces' => $query['backtraces'],
        ];
    }

    /**
     * @param array<string, mixed> $score
     *
     * @return array{
     *     sql: string,
     *     time: string,
     *     connection: string,
     *     driver: string,
     *     backtraces: list<string>
     * }
     *
     * @noinspection PhpIncompatibleReturnTypeInspection
     */
    private function matchQuery(array $score): array
    {
        return self::$queries->first(
            static fn (array $query): bool => $score['Sample'] === $query['sql'],
            static fn (): array => self::$queries
                ->map(static function (array $query) use ($score): array {
                    $query['similarity'] = similar_text((string) $score['Sample'], (string) $query['sql']); // @codeCoverageIgnore

                    return $query; // @codeCoverageIgnore
                })
                ->sortByDesc('similarity')
                ->first()
        );
    }
}
