<?php

namespace Tests\Feature;

use Tests\TestCase;

class PublicLegalPagesTest extends TestCase
{
    public function test_public_pages_render_content_without_authentication(): void
    {
        $this->get('/')->assertOk()->assertSee('A Christian study companion')->assertSee('Privacy Policy');
        $this->get('/privacy')->assertOk()->assertSee('Google API Services User Data Policy')->assertSee('OpenAI')->assertSee('Account Deletion');
        $this->get('/terms')->assertOk()->assertSee('Terms of Service')->assertSee('copyright')->assertSee('YouTube Terms of Service');
        $this->get('/account-deletion')->assertOk()->assertSee('Delete your account in LUMA')->assertSee('current password');
        $this->get('/support')->assertOk()->assertSee('Support')->assertSee('official public support email');
    }
}
