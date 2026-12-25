<?php
namespace verbb\cpnav\controllers;

use verbb\cpnav\CpNav;
use verbb\cpnav\helpers\Plugin as CpNavPluginHelper;

use craft\web\Controller;

use yii\web\BadRequestHttpException;
use yii\web\Response;

class AdminController extends Controller
{
    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        $this->requireAdmin();

        return parent::beforeAction($action);
    }

    public function actionIndex(): Response
    {
        $layoutId = $this->request->getParam('layoutId');

        if ($layoutId !== null) {
            $layoutId = filter_var($layoutId, FILTER_VALIDATE_INT);

            if (!$layoutId || $layoutId < 1) {
                throw new BadRequestHttpException('Invalid navigation layout.');
            }
        }

        $layouts = CpNav::$plugin->getLayouts()->getAllLayouts();
        $layout = CpNav::$plugin->getLayouts()->getLayoutById($layoutId, true);

        // Plugins can add menu items based on their own data, which the cached catalog can't track.
        CpNav::$plugin->getNavSources()->getTree(true);

        CpNavPluginHelper::registerBuilderAssets();

        return $this->renderTemplate('cp-nav/admin', [
            'layouts' => $layouts,
            'layout' => $layout,
            'layoutOptions' => array_map(
                fn($item) => ['id' => $item->id, 'name' => $item->name],
                $layouts,
            ),
        ]);
    }
}
