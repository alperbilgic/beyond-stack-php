<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Services\Catalog\SkillCatalogImporter;
use Illuminate\Database\Seeder;

class SkillCatalogSeeder extends Seeder
{
    public function run(): void
    {
        app(SkillCatalogImporter::class)->import();
    }
}
