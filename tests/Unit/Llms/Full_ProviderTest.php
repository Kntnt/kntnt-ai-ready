<?php
/**
 * Unit tests for the llms-full.txt singleton provider.
 *
 * Full_Provider mirrors Index_Provider for the full-text aggregate
 * (docs/spec/llms-txt.md §4.1): it matches the home-relative `/llms-full.txt` to
 * a version-stamped identity, delegates to Full_Builder as text/plain, advertises
 * nothing, and declares its exact serve pattern.
 *
 * @package Tests\Unit
 * @since   0.2.0
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use Kntnt\Ai_Ready\Core\Artifact\Discovery_Context;
use Kntnt\Ai_Ready\Core\Artifact\Identity;
use Kntnt\Ai_Ready\Core\Artifact\Link_Relation;
use Kntnt\Ai_Ready\Core\Artifact\Request;
use Kntnt\Ai_Ready\Core\Cache\Cache_Version;
use Kntnt\Ai_Ready\Core\Markdown_Alternate;
use Kntnt\Ai_Ready\Llms\Full_Builder;
use Kntnt\Ai_Ready\Llms\Full_Provider;

beforeEach(function (): void {
    $this->builder = Mockery::mock(Full_Builder::class);
    $this->version = Mockery::mock(Cache_Version::class);
    $this->locator = Mockery::mock(Markdown_Alternate::class);
    $this->provider = new Full_Provider($this->builder, $this->version, $this->locator);
});

describe('Full_Provider', function (): void {

    it('refuses the full singleton outside the configured installation', function (): void {
        Functions\when('get_option')->justReturn('https://example.com/blog');
        Functions\when('wp_parse_url')->alias(fn(string $url, int $component = -1): mixed => parse_url($url, $component));
        $this->version->shouldReceive('current')->andReturn(8);
        $provider = new Full_Provider($this->builder, $this->version, new Markdown_Alternate());

        expect($provider->match(new Request('GET', '/llms-full.txt')))->toBeNull();
        expect($provider->match(new Request('GET', '/blog/llms-full.txt'))?->key)->toBe('llms-full-v8');
    });

    it('matches /llms-full.txt to a version-stamped identity', function (): void {
        $this->locator->shouldReceive('home_relative')->with('/llms-full.txt')->andReturn('/llms-full.txt');
        $this->version->shouldReceive('current')->andReturn(8);

        $identity = $this->provider->match(new Request('GET', '/llms-full.txt'));

        expect($identity->kind)->toBe('llms-full');
        expect($identity->key)->toBe('llms-full-v8');
        expect($identity->source_id)->toBe(0);
    });

    it('returns null for the index path', function (): void {
        $this->locator->shouldReceive('home_relative')->with('/llms.txt')->andReturn('/llms.txt');

        expect($this->provider->match(new Request('GET', '/llms.txt')))->toBeNull();
    });

    it('generates a text/plain artifact built by the full builder', function (): void {
        $this->builder->shouldReceive('build')->andReturn("# My Site\n\n# About\n");

        $artifact = $this->provider->generate(new Identity('llms-full', 'llms-full-v8'));

        expect($artifact->bytes)->toBe("# My Site\n\n# About\n");
        expect($artifact->content_type)->toBe('text/plain; charset=utf-8');
    });

    it('advertises nothing for a page-scoped (non-null post) context', function (): void {
        expect($this->provider->advertise(new Discovery_Context(new WP_Post())))->toBe([]);
    });

    it('advertises the llms-full.txt singleton on the site-scoped (null-post) call', function (): void {
        Functions\when('get_option')->justReturn('https://example.com');
        Functions\when('home_url')->alias(fn(string $path = ''): string => 'https://example.com' . $path);

        $relations = $this->provider->advertise(new Discovery_Context(null));

        expect($relations)->toHaveCount(1);
        expect($relations[0])->toBeInstanceOf(Link_Relation::class);
        expect($relations[0]->href)->toBe('https://example.com/llms-full.txt');
        expect($relations[0]->rel)->toBe('related');
        expect($relations[0]->type)->toBe('text/plain');
    });

    it('declares the exact /llms-full.txt serve shape', function (): void {
        $pattern = $this->provider->serve_pattern();

        expect($pattern->match)->toBe('exact');
        expect($pattern->kind)->toBe('llms-full');
        expect($pattern->path)->toBe('/llms-full.txt');
        expect($pattern->key)->toBe('llms-full');
        expect($pattern->content_type)->toBe('text/plain; charset=utf-8');
    });

});
