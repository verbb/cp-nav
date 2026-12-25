<?php

use nystudio107\pluginvite\services\VitePluginService;
use verbb\cpnav\CpNav;
use verbb\cpnav\helpers\Plugin;
use yii\i18n\MessageSource;

it('sends translated messages to pages that use them in JavaScript', function(string $method, string $message) {
    $i18n = Craft::$app->getI18n();
    $source = $i18n->translations['cp-nav'] ?? null;
    $originalView = Craft::$app->getView();
    $view = clone $originalView;
    Craft::$app->set('view', $view);
    $i18n->translations['cp-nav'] = new class(['forceTranslation' => true]) extends MessageSource {
        protected function translateMessage($category, $message, $language): string
        {
            return 'DE ' . $message;
        }
    };

    // The console has no Vite manifest to read.
    $vite = CpNav::$plugin->getVite();
    CpNav::$plugin->set('vite', new class extends VitePluginService {
        public function init(): void
        {
        }

        public function register(string $path, bool $asyncCss = true, array $scriptTagAttrs = [], array $cssTagAttrs = []): void
        {
        }

        public function devServerRunning(): bool
        {
            return false;
        }
    });

    try {
        Plugin::$method();
        expect(json_encode($view->js, JSON_UNESCAPED_UNICODE))->toContain('DE ' . $message);
    } finally {
        CpNav::$plugin->set('vite', $vite);
        $i18n->translations['cp-nav'] = $source;
        Craft::$app->set('view', $originalView);
    }
})->with([
    'builder' => ['registerBuilderAssets', 'New menu item'],
    'layouts' => ['registerSettingsAssets', 'Are you sure you want to permanently delete this layout'],
]);

it('lists every JavaScript message in the English file', function() {
    $assets = dirname(__DIR__, 2) . '/src/web/assets';
    $messages = [];

    foreach (['builder', 'settings'] as $asset) {
        $directory = new RecursiveDirectoryIterator("$assets/$asset/src", FilesystemIterator::SKIP_DOTS);

        foreach (new RecursiveIteratorIterator($directory) as $file) {
            if (in_array($file->getExtension(), ['ts', 'tsx', 'js'], true)) {
                $source = file_get_contents($file);
                preg_match_all("/(?<![\w.])t\(\s*(?:[\w.!]+\s*\?\s*'([^']+)'\s*:\s*)?'([^']+)'/", $source, $builder);
                preg_match_all("/Craft\.t\(\s*'cp-nav',\s*'([^']+)'/", $source, $direct);
                // The form's error texts reach t() through a variable.
                preg_match_all("/errors\.\w+ = '([^']+)'/", $source, $errors);
                array_push($messages, ...$builder[1], ...$builder[2], ...$direct[1], ...$errors[1]);
            }
        }
    }

    $messages = array_unique(array_filter($messages));
    $english = require dirname(__DIR__, 2) . '/src/translations/en/cp-nav.php';

    expect(count($messages))->toBeGreaterThan(50);
    expect(array_values(array_diff($messages, array_keys($english))))->toBe([]);
});
