<?php
declare(strict_types=1);

namespace Guard\Core;

final class View
{
    /** @var array<string, mixed> shared with every template */
    public array $shared = [];

    public function __construct(private string $dir)
    {
    }

    /** @param array<string, mixed> $vars */
    public function render(string $template, array $vars = [], ?string $layout = 'layout'): string
    {
        $content = $this->partial($template, $vars);
        if ($layout === null) {
            return $content;
        }
        return $this->partial($layout, ['content' => $content] + $vars);
    }

    /** @param array<string, mixed> $vars */
    public function partial(string $template, array $vars = []): string
    {
        $file = $this->dir . '/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('Missing view: ' . $template);
        }
        $vars += $this->shared;
        $vars['view'] = $this;
        return (static function (string $__file, array $__vars): string {
            extract($__vars, EXTR_SKIP);
            ob_start();
            try {
                include $__file;
                return (string) ob_get_clean();
            } catch (\Throwable $e) {
                ob_end_clean();
                throw $e;
            }
        })($file, $vars);
    }
}
