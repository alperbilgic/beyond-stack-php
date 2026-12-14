<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Catalog\SkillCatalogImporter;
use Illuminate\Console\Command;

class ImportSkillCatalog extends Command
{
    protected $signature = 'catalog:import {path? : Optional path to the skills JSON file}';

    protected $description = 'Import the skill catalog from skills.json into the database';

    public function handle(SkillCatalogImporter $importer): int
    {
        $pathArgument = $this->argument('path');
        $path = is_string($pathArgument) && $pathArgument !== '' ? $pathArgument : null;

        $count = $importer->import($path);

        $this->info("Imported {$count} skills.");

        return self::SUCCESS;
    }
}
