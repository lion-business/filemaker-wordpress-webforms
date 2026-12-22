<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use Closure;
use FileMakerForms\Security\AdminActionGuard;
use InvalidArgumentException;
use RuntimeException;

defined('ABSPATH') || exit;

/** @phpstan-import-type Source from ScriptSourceStore */
final class ScriptSourceAdminWorkflow
{
    public const ACTION = 'filemaker_forms_script_source_save';
    /** @var Closure(): ScriptSourceStore */
    private readonly Closure $factory;

    /** @param (Closure(): ScriptSourceStore)|null $factory */
    public function __construct(?Closure $factory = null)
    {
        $this->factory = $factory ?? static function(): ScriptSourceStore {
            global $wpdb;

            return new ScriptSourceStore(new CatalogueConnection(), new CatalogueTables($wpdb->prefix));
        };
    }

    /** @return Source|null */
    public function find(string $id): ?array
    {
        $this->permission();

        return ($this->factory)()->find($id);
    }

    /** @return array{items: list<Source>, next: ?string} */
    public function page(?string $after = null): array
    {
        $this->permission();

        return ($this->factory)()->page($after);
    }

    /**
     * @param array<string, mixed> $input
     * @return Source
     */
    public function save(string $method, string $nonce, array $input): array
    {
        (new AdminActionGuard())->authorize($method,
            static fn(): bool => current_user_can('manage_options'),
            static fn(): bool => strlen($nonce) <= 128 && in_array(wp_verify_nonce($nonce, self::ACTION), [1, 2], true)
        );

        $this->permission();

        $id = $this->text($input, 'id', 36);
        $generation = $this->text($input, 'generation', 16);
        $parameterSet = $this->text($input, 'parameter_set', 1);
        $parameter = $this->text($input, 'parameter', 2048);
        $locale = $this->text($input, 'legacy_locale', 12);

        if (preg_match('/^(?:0|[1-9][0-9]{0,15})$/D', $generation) !== 1 || !in_array($parameterSet, ['0', '1'], true) || ($parameterSet === '0' && $parameter !== '')) {
            throw new InvalidArgumentException('SCRIPT_SOURCE_INPUT_INVALID');
        }

        $definition = new ScriptSourceDefinition($this->text($input, 'connection_id', 36), $this->text($input, 'database', 255), $this->text($input, 'layout', 255), $this->text($input, 'script', 255),
            $parameterSet === '1' ? $parameter : null, $this->text($input, 'format', 9), $locale === '' ? null : $locale);

        return ($this->factory)()->save(get_current_blog_id(), $id === '' ? null : $id, (int) $generation, $this->text($input, 'name', 764), $definition);
    }

    private function permission(): void
    {
        if (!current_user_can('manage_options')) {
            throw new RuntimeException('FORBIDDEN', 403);
        }

        if (is_multisite()) {
            throw new RuntimeException('SCRIPT_SOURCE_MULTISITE_UNSUPPORTED');
        }
    }

    /** @param array<string, mixed> $input */
    private function text(array $input, string $key, int $max): string
    {
        $value = $input[$key] ?? '';

        if (!is_string($value) || strlen($value) > $max) {
            throw new InvalidArgumentException('SCRIPT_SOURCE_INPUT_INVALID');
        }

        return $value;
    }
}