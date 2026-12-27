<?php

namespace facilo\rumbo\Craft\controllers;

use Craft;
use craft\web\Controller;
use facilo\rumbo\Core\Providers\GeoResult;
use facilo\rumbo\Plugin;
use yii\web\Response;

/** Address type-ahead and reverse lookups for the field editor in the control panel (F1, F8). */
class GeoController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requireCpRequest();
        $this->requireAcceptsJson();
        return parent::beforeAction($action);
    }

    public function actionSuggest(): Response
    {
        $request = Craft::$app->getRequest();
        $q = trim((string)$request->getParam('q', ''));
        if (mb_strlen($q) < 3) {
            return $this->asJson(['ok' => true, 'results' => []]);
        }
        // The field sends both lists as comma-separated text.
        $list = fn(string $key) => array_values(array_filter(array_map('trim', explode(',', implode(',', (array)$request->getParam($key, [])))), fn(string $v) => $v !== ''));
        $countries = $list('countries');
        // West, south, east, north, as the field setting has them.
        $area = array_map('floatval', $list('bias'));
        $bias = count($area) === 4 ? array_combine(['minLng', 'minLat', 'maxLng', 'maxLat'], $area) : null;
        $geo = Plugin::getInstance()->geocoding;
        $results = $geo->lookup(mb_substr($q, 0, 200), $countries, 5, $bias, true);
        return $this->asJson([
            'ok' => $geo->lastError === null,
            'error' => $geo->lastError,
            'results' => array_map(self::row(...), $results),
        ]);
    }

    public function actionReverse(): Response
    {
        $request = Craft::$app->getRequest();
        $lat = (float)$request->getRequiredParam('lat');
        $lng = (float)$request->getRequiredParam('lng');
        $geo = Plugin::getInstance()->geocoding;
        $result = $geo->reverse($lat, $lng);
        return $this->asJson(['ok' => $geo->lastError === null, 'error' => $geo->lastError, 'results' => $result ? [self::row($result)] : []]);
    }

    /** A result the way field.js reads it, where the address line is "address". */
    private static function row(GeoResult $r): array
    {
        return ['address' => $r->formatted] + $r->toArray();
    }
}
