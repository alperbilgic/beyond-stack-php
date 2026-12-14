<?php

declare(strict_types=1);

namespace App\Enums;

enum ExerciseVariant: string
{
    case Intro = 'intro';
    case Port = 'port';
    case Practice = 'practice';
}
