<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Models\Skill;

final class SkillMatcher
{
    /**
     * @var array<string, string>
     */
    public const ALIASES = [
        'REST APIs' => 'REST API',
        'RESTful' => 'REST API',
        'RESTful API' => 'REST API',
        'RESTful APIs' => 'REST API',
        'Postgres' => 'PostgreSQL',
        'JS' => 'JavaScript',
        'TS' => 'TypeScript',
        'React' => 'React.js',
        'React JS' => 'React.js',
        'ReactJS' => 'React.js',
        'Node' => 'Node.js',
        'Node JS' => 'Node.js',
        'NodeJS' => 'Node.js',
        'Vue' => 'Vue.js',
        'Vue JS' => 'Vue.js',
        'VueJS' => 'Vue.js',
        'Next JS' => 'Next.js',
        'NextJS' => 'Next.js',
        'Nest JS' => 'Nest.js',
        'NestJS' => 'Nest.js',
        'Express JS' => 'Express.js',
        'ExpressJS' => 'Express.js',
        'ASP.NET' => '.NET',
        'ASP.NET Core' => '.NET Core',
        'Golang' => 'Golang',
        'K8s' => 'Kubernetes',
        'Tailwind CSS' => 'Tailwind',
        'Power BI' => 'Microsoft Power BI',
    ];

    /**
     * @return list<Skill>
     */
    public function findInText(string $text): array
    {
        $text = mb_scrub($text, 'UTF-8');

        if (trim($text) === '') {
            return [];
        }

        $catalogSkills = Skill::query()
            ->where('is_catalog', true)
            ->orderBy('id')
            ->get();

        if ($catalogSkills->isEmpty()) {
            return [];
        }

        /** @var array<string, Skill> $byLowerName */
        $byLowerName = [];
        /** @var list<array{term: string, skill: Skill}> $terms */
        $terms = [];

        foreach ($catalogSkills as $skill) {
            $byLowerName[mb_strtolower($skill->name)] = $skill;
            $terms[] = ['term' => $skill->name, 'skill' => $skill];
        }

        foreach (self::ALIASES as $alias => $targetName) {
            $target = $byLowerName[mb_strtolower($targetName)] ?? null;
            if ($target !== null) {
                $terms[] = ['term' => $alias, 'skill' => $target];
            }
        }

        usort($terms, static function (array $left, array $right): int {
            $lengthCompare = mb_strlen($right['term']) <=> mb_strlen($left['term']);

            return $lengthCompare !== 0
                ? $lengthCompare
                : $left['skill']->id <=> $right['skill']->id;
        });

        /** @var list<array{0: int, 1: int}> $consumed */
        $consumed = [];
        /** @var array<int, array{offset: int, skill: Skill}> $matched */
        $matched = [];

        foreach ($terms as $candidate) {
            $escaped = str_replace(' ', '[\s\x{00A0}]+', preg_quote($candidate['term'], '/'));
            $lookbehind = strcasecmp($candidate['term'], 'JS') === 0
                ? '(?<![\p{L}\p{N}_.])'
                : '(?<![\p{L}\p{N}_])';
            $pattern = '/'.$lookbehind.$escaped.'(?![\p{L}\p{N}_])/iu';

            if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) <= 0) {
                continue;
            }

            foreach ($matches[0] as $match) {
                $start = $match[1];
                $end = $start + strlen($match[0]);

                if ($this->overlapsConsumed($start, $end, $consumed)) {
                    continue;
                }

                $consumed[] = [$start, $end];

                $skill = $candidate['skill'];
                if (! isset($matched[$skill->id]) || $start < $matched[$skill->id]['offset']) {
                    $matched[$skill->id] = [
                        'offset' => $start,
                        'skill' => $skill,
                    ];
                }
            }
        }

        usort($matched, static function (array $left, array $right): int {
            $offsetCompare = $left['offset'] <=> $right['offset'];

            return $offsetCompare !== 0
                ? $offsetCompare
                : $left['skill']->id <=> $right['skill']->id;
        });

        return array_map(
            static fn (array $item): Skill => $item['skill'],
            $matched,
        );
    }

    public function findByName(string $name): ?Skill
    {
        $normalized = mb_strtolower(trim(mb_scrub($name, 'UTF-8')));
        if ($normalized === '') {
            return null;
        }

        $match = Skill::query()
            ->where('is_catalog', true)
            ->whereRaw('LOWER(name) = ?', [$normalized])
            ->orderBy('id')
            ->first();

        if ($match !== null || preg_match('/[^\x00-\x7F]/', $normalized) !== 1) {
            return $match;
        }

        return Skill::query()
            ->where('is_catalog', true)
            ->orderBy('id')
            ->get()
            ->first(static fn (Skill $skill): bool => mb_strtolower($skill->name) === $normalized);
    }

    /**
     * @param  list<array{0: int, 1: int}>  $consumed
     */
    private function overlapsConsumed(int $start, int $end, array $consumed): bool
    {
        foreach ($consumed as [$consumedStart, $consumedEnd]) {
            if ($start < $consumedEnd && $end > $consumedStart) {
                return true;
            }
        }

        return false;
    }
}
