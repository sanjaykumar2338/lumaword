<?php

namespace Tests\Feature;

use Tests\TestCase;

class PublicLegalPagesTest extends TestCase
{
    public function test_public_pages_render_content_without_authentication(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('A Christian study companion')
            ->assertSee('Privacy Policy')
            ->assertSee('Terms of Service')
            ->assertSee('Contact Support')
            ->assertSee('Account Deletion')
            ->assertSee('YouTube and Google data')
            ->assertSee('Google OAuth');
        $this->get('/privacy')->assertOk()
            ->assertSee('Google API Services User Data Policy')
            ->assertSee('Google Privacy Policy')
            ->assertSee('Before LUMA starts Google authorization')
            ->assertSee('OpenAI')
            ->assertSee('Account Deletion');
        $this->get('/terms')->assertOk()->assertSee('Terms of Service')->assertSee('copyright')->assertSee('YouTube Terms of Service');
        $this->get('/account-deletion')->assertOk()->assertSee('Delete your account in LUMA')->assertSee('current password');
        $this->get('/support')->assertOk()->assertSee('Support')->assertSee('mailto:support@lumaword.app');
    }
}
