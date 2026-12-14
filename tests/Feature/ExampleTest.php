<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * Without a selected learner the home page sends the visitor to the picker.
     */
    public function test_home_redirects_without_selected_learner(): void
    {
        $response = $this->get('/');

        $response->assertRedirect(route('learners.index'));
    }
}
