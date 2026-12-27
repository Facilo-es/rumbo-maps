<?php

namespace facilo\rumbo\Craft;

use craft\base\Component;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Element\Queries\Events\ElementHydrated;
use CraftCms\Cms\Element\Queries\Events\ElementHydrating;
use facilo\rumbo\Core\Geo;
use facilo\rumbo\Craft\fields\Location;
use facilo\rumbo\Plugin;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;

/**
 * Distance search on element queries (F4, F5):
 * `craft.entries.location({ near: 'Valencia', within: 25, unit: 'km' }).orderBy('distance')`,
 * plus the old plugin's `{ location, radius, unit, country }` and `{ coordinate }` keys.
 *
 * Craft 6 (2.x): runs from the Location field's modifyQuery() while Craft builds its single
 * query: joins {{%rumbo_locations}}, filters by an indexed box first and the exact
 * great-circle distance second, and swaps a `distance` key in the order for the computed
 * distance. Plain SQL that runs on MySQL, MariaDB and PostgreSQL alike.
 */
class Proximity extends Component
{
    private const EARTH_KM = 6371.0088;
    /** Reaches the whole Earth in km or miles; also keeps 1e999 from reaching the SQL as INF. */
    private const MAX_WITHIN = 50000.0;
    /** {{%rumbo_locations}} without Yii's markers: Laravel adds the table prefix itself. */
    public const LOCATIONS_TABLE = 'rumbo_locations';
    /** Selected distance columns are named this plus the field handle. */
    private const ALIAS_PREFIX = 'rumboDistance_';

    /** The last reason a search point couldn't be found, for the locator and the log. */
    public ?string $lastError = null;

    /** @var \WeakMap<ElementQuery, array<string, true>> handles already applied per query, because Craft 6 calls modifyQuery once per field UID */
    private ?\WeakMap $applied = null;

    /**
     * Craft 6: called from Location::modifyQuery() while Craft builds the query (beforeQuery callbacks),
     * with $where the nested where builder for this field and $query the element query itself.
     */
    public function modify(Builder $where, ElementQuery $query, string $handle, array $params): void
    {
        $this->applied ??= new \WeakMap();
        if (isset($this->applied[$query][$handle])) {
            return;
        }
        $done = $this->applied[$query] ?? [];
        $done[$handle] = true;
        $this->applied[$query] = $done;

        $fieldIds = [];
        foreach ($query->customFields ?? [] as $field) {
            if ($field instanceof Location && $field->handle === $handle) {
                $fieldIds[$field->id] = true;
            }
        }
        $alias = null;
        if (!Plugin::getInstance()->isPro()) {
            Plugin::getInstance()->locations->warnOnce('location query');
        } elseif ($fieldIds) {
            $alias = $this->apply($where, $query, $handle, array_keys($fieldIds), $params);
        }
        $this->rewriteOrder($query, $alias);
    }

    public static function isProximity(array $params): bool
    {
        return (bool)array_intersect(array_keys($params), ['near', 'location', 'coordinate', 'covers', 'lat']);
    }

    /** @param int[] $fieldIds */
    private function apply(Builder $where, ElementQuery $query, string $handle, array $fieldIds, array $params): ?string
    {
        $settings = Plugin::getInstance()->getSettings();
        $unit = in_array($params['unit'] ?? null, ['km', 'mi', 'miles', 'kilometers'], true) ? (str_starts_with($params['unit'], 'm') ? 'mi' : 'km') : $settings->unit;
        $covers = $params['covers'] ?? null;
        $near = $covers ?? $params['near'] ?? $params['location'] ?? (isset($params['coordinate']) ? ['coordinate' => $params['coordinate']] : null) ?? (isset($params['lat']) ? $params : null);
        $country = isset($params['country']) && is_string($params['country']) ? strtoupper(substr($params['country'], 0, 2)) : null;
        $within = $params['within'] ?? $params['radius'] ?? null;
        $within = is_numeric($within) && $within > 0 ? min((float)$within, self::MAX_WITHIN) : null;

        $point = $this->resolve($near, $country);
        $t = 'rumbo_' . preg_replace('/\W/', '', $handle);
        // Craft 6 has one query (no sub-query): join, select and order all go on it.
        $builder = $query->getQuery();
        $builder->join(self::LOCATIONS_TABLE . " as $t", function(JoinClause $join) use ($t, $fieldIds) {
            $join->on("$t.elementId", '=', 'elements.id')
                ->on("$t.siteId", '=', 'elements_sites.siteId')
                ->whereIn("$t.fieldId", $fieldIds);
        });
        if ($country) {
            $where->where("$t.countryCode", $country);
        }
        if ($point === null) {
            // A place we can't find matches nothing, rather than everything.
            $where->whereRaw('0=1');
            return null;
        }

        $grammar = $builder->getGrammar();
        $km = $this->distanceSql($grammar->wrap("$t.lat"), $grammar->wrap("$t.lng"), $point['lat'], $point['lng']);
        $factor = $unit === 'mi' ? 1 / Geo::KM_PER_MILE : 1.0;
        $alias = self::ALIAS_PREFIX . preg_replace('/\W/', '', $handle);
        $builder->addSelect(new Expression("($km) * $factor as " . $grammar->wrap($alias)));

        if ($covers !== null) {
            $where->whereNotNull("$t.serviceRadius");
            $where->whereRaw("($km) <= " . $grammar->wrap("$t.serviceRadius"));
        } elseif ($within !== null) {
            $radiusKm = $unit === 'mi' ? Geo::milesToKm($within) : $within;
            $box = Geo::boundingBox($point['lat'], $point['lng'], $radiusKm);
            $where->whereBetween("$t.lat", [$box['minLat'], $box['maxLat']]);
            if ($box['minLng'] !== null) {
                $where->whereBetween("$t.lng", [$box['minLng'], $box['maxLng']]);
            }
            $where->whereRaw("($km) <= " . (float)$radiusKm);
        }
        return $alias;
    }

    /** @return array{lat:float,lng:float}|null */
    private function resolve(mixed $near, ?string $country): ?array
    {
        $this->lastError = null;
        $point = Geo::parseLatLng($near);
        if ($point !== null) {
            return $point;
        }
        if (is_string($near) && trim($near) !== '') {
            $result = Plugin::getInstance()->geocoding->place(trim($near), $country);
            if ($result !== null) {
                return ['lat' => $result->lat, 'lng' => $result->lng];
            }
            $this->lastError = Plugin::getInstance()->geocoding->lastError ?? 'not found';
            return null;
        }
        $this->lastError = 'no search point';
        return null;
    }

    private function distanceSql(string $latCol, string $lngCol, float $lat, float $lng): string
    {
        $lat = sprintf('%.9F', $lat);
        $lng = sprintf('%.9F', $lng);
        // Haversine, clamped so rounding never pushes ASIN out of its domain.
        return sprintf(
            '%1$s * 2 * ASIN(SQRT(LEAST(1, POWER(SIN(RADIANS(%2$s - %4$s) / 2), 2) + COS(RADIANS(%4$s)) * COS(RADIANS(%2$s)) * POWER(SIN(RADIANS(%3$s - %5$s) / 2), 2))))',
            self::EARTH_KM,
            $latCol,
            $lngCol,
            $lat,
            $lng
        );
    }

    /** Swaps a `distance` order for the computed column (or drops it when there is none). Runs before Craft applies its own order mapping. */
    private function rewriteOrder(ElementQuery $query, ?string $alias): void
    {
        $builder = $query->getQuery();
        if (empty($builder->orders)) {
            return;
        }
        $orders = [];
        foreach ($builder->orders as $order) {
            if (($order['column'] ?? null) === 'distance') {
                if ($alias === null) {
                    continue;
                }
                $order['column'] = $alias;
            }
            $orders[] = $order;
        }
        $builder->orders = $orders ?: null;
    }

    /** @var array<string, float|null> handle => distance, for the element being built */
    private array $pending = [];

    /** Takes the distance columns out of the row, because Craft sets every row key on the element. */
    public function hydrating(ElementHydrating $event): void
    {
        $this->pending = [];
        foreach ($event->row as $key => $value) {
            if (is_string($key) && str_starts_with($key, self::ALIAS_PREFIX)) {
                $this->pending[substr($key, strlen(self::ALIAS_PREFIX))] = $value === null ? null : (float)$value;
                unset($event->row[$key]);
            }
        }
    }

    public function hydrated(ElementHydrated $event): void
    {
        if (!$this->pending) {
            return;
        }
        foreach ($this->pending as $handle => $distance) {
            $value = $event->element->getFieldValue($handle);
            if ($value instanceof LocationValue) {
                $value->distance = $distance;
            }
        }
        $this->pending = [];
    }
}
