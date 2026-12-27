<?php

namespace App\Application;

use App\Application\Underground\UndergroundFacilityBenefits;
use App\Domain\Facility\FacilityCapacityService;
use App\Domain\Facility\FacilityRankPolicy;
use App\Domain\Map\NationLandAreaCalculator;
use App\Models\FacilityDefinition;
use App\Models\MapCell;
use App\Models\Nation;
use App\Models\NationResource;
use App\Models\World;
use Illuminate\Database\Eloquent\Collection;

final class NationBasicStatusProjection
{
    /** @var array<string, string> */
    private const FACILITY_STATUS_FIELDS = [
        'farm' => 'farm_capacity_people',
        'factory' => 'factory_capacity_people',
        'mine' => 'mine_capacity_people',
    ];

    public function __construct(
        private readonly NationLandAreaCalculator $landArea,
        private readonly FacilityCapacityService $facilityCapacities,
        private readonly FacilityRankPolicy $facilityRanks,
        private readonly UndergroundFacilityBenefits $undergroundBenefits,
    ) {}

    /**
     * @return array{
     *     total_population: int,
     *     territory_cell_count: int,
     *     owned_land_cells: int,
     *     food_total_tons: int,
     *     farm_capacity_people: int,
     *     factory_capacity_people: int,
     *     mine_capacity_people: int
     * }
     */
    public function forNation(Nation $nation): array
    {
        $world = $nation->world()->firstOrFail();

        return $this->projectForNationIds($world, [$nation->id])[$nation->id];
    }

    /**
     * @param  Collection<int, Nation>  $nations
     * @return array<int, array{
     *     total_population: int,
     *     territory_cell_count: int,
     *     owned_land_cells: int,
     *     food_total_tons: int,
     *     farm_capacity_people: int,
     *     factory_capacity_people: int,
     *     mine_capacity_people: int
     * }>
     */
    public function forWorld(World $world, Collection $nations): array
    {
        return $this->projectForNationIds($world, $nations->modelKeys());
    }

    /**
     * Both a single nation and the world ranking use the same aggregates.
     * Only grouped rows cross the database boundary, not every owned MapCell.
     *
     * @param  list<int>  $nationIds
     * @return array<int, array{
     *     total_population: int,
     *     territory_cell_count: int,
     *     owned_land_cells: int,
     *     food_total_tons: int,
     *     farm_capacity_people: int,
     *     factory_capacity_people: int,
     *     mine_capacity_people: int
     * }>
     */
    private function projectForNationIds(World $world, array $nationIds): array
    {
        if ($nationIds === []) {
            return [];
        }

        $areas = $this->landArea->forNationIds($world, $nationIds);
        $foodTotals = $this->foodTotals($nationIds);
        $undergroundCapacityBonuses = $this->undergroundBenefits->workforceCapacityBonuses($nationIds);
        $rulesetSettings = $world->rulesetVersion()->firstOrFail()->settings;
        $projection = [];

        foreach ($nationIds as $nationId) {
            $projection[$nationId] = [
                'total_population' => 0,
                'territory_cell_count' => 0,
                'owned_land_cells' => $areas[$nationId] ?? 0,
                'food_total_tons' => $foodTotals[$nationId] ?? 0,
                'farm_capacity_people' => $undergroundCapacityBonuses[$nationId]['farm_capacity_people'],
                'factory_capacity_people' => $undergroundCapacityBonuses[$nationId]['factory_capacity_people'],
                'mine_capacity_people' => 0,
            ];
        }

        $definitions = FacilityDefinition::query()
            ->whereIn('key', array_keys(self::FACILITY_STATUS_FIELDS))
            ->get()
            ->keyBy('id');
        $groups = MapCell::query()
            ->selectRaw('owner_nation_id, facility_definition_id, facility_scale, COUNT(*) AS cell_count, SUM(population) AS population_total')
            ->whereIn('owner_nation_id', $nationIds)
            ->groupBy('owner_nation_id', 'facility_definition_id', 'facility_scale')
            ->get();
        foreach ($groups as $group) {
            $nationId = (int) $group->owner_nation_id;
            $count = (int) $group->getRawOriginal('cell_count');
            $projection[$nationId]['total_population'] += (int) $group->getRawOriginal('population_total');
            $projection[$nationId]['territory_cell_count'] += $count;
            $definition = $definitions->get((int) $group->facility_definition_id);
            if (! $definition instanceof FacilityDefinition) {
                continue;
            }
            if ($group->facility_scale === null) {
                throw new \DomainException('Facility has incomplete workforce capacity state.');
            }
            $field = self::FACILITY_STATUS_FIELDS[$definition->key];
            $projection[$nationId][$field] += $this->facilityCapacities->capacityPeople(
                $definition,
                $group->facility_scale,
                $this->facilityRanks->maximumScale($rulesetSettings, $definition),
            ) * $count;
        }

        return $projection;
    }

    /**
     * @param  list<int>  $nationIds
     * @return array<int, int>
     */
    private function foodTotals(array $nationIds): array
    {
        $totals = NationResource::query()
            ->selectRaw('nation_resources.nation_id, SUM(nation_resources.amount) AS food_total_tons')
            ->join(
                'resource_definitions',
                'resource_definitions.id',
                '=',
                'nation_resources.resource_definition_id',
            )
            ->whereIn('nation_resources.nation_id', $nationIds)
            ->where('resource_definitions.category', 'food')
            ->groupBy('nation_resources.nation_id')
            ->pluck('food_total_tons', 'nation_resources.nation_id')
            ->map(static fn (mixed $total): int => (int) $total)
            ->all();

        /** @var array<int, int> $totals */
        return $totals;
    }
}
