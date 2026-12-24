<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Fixtures;

final class CountBreadcrumbs
{
    /**
     * @param  array<string, mixed>  $breadcrumb
     * @return array<string, mixed>|null
     */
    public function __invoke(array $breadcrumb): ?array
    {
        return $breadcrumb['message'] === 'keep' ? ['message' => 'keep (seen)'] + $breadcrumb : null;
    }
}
