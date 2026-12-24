<?php

namespace Tests\Feature;

use Tests\TestCase;

class HomePageTest extends TestCase
{
    public function test_home_page_leads_to_the_sign_in_page(): void
    {
        $this->get('/')->assertRedirect('/portal');
        $this->get('/portal')->assertRedirect('/login');
        $this->get('/login')->assertOk();
    }
}
