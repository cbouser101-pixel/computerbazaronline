<?php
declare(strict_types=1);

namespace LeadOps\Core;

use RuntimeException;

final class View
{
    private string $viewsDir;

    public function __construct(string $viewsDir)
    {
        $this->viewsDir = rtrim($viewsDir, '\\/');
    }

    /**
     * @param array<string, mixed> $__vars
     */
    public function render(string $__template, array $__vars = [], ?string $__layout = 'layouts/app'): string
    {
        $content = $this->renderPartial($__template, $__vars);
        if ($__layout === null) {
            return $content;
        }
        $__vars['content'] = $content;
        return $this->renderPartial($__layout, $__vars);
    }

    /**
     * @param array<string, mixed> $__vars
     */
    public function renderPartial(string $__template, array $__vars = []): string
    {
        $__clean = str_replace(['..', '\\'], ['', '/'], ltrim($__template, '/'));
        $__file = $this->viewsDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $__clean) . '.php';
        if (!is_file($__file)) {
            throw new RuntimeException('View not found: ' . $__clean);
        }
        extract($__vars, EXTR_SKIP);
        ob_start();
        require $__file;
        return (string) ob_get_clean();
    }
}
