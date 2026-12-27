<?php

namespace App\Application;

use App\Application\Underground\UndergroundFacilityBenefits;
use App\Domain\Map\GridCoordinate;
use App\Domain\Secretary\SecretaryDemographicPolicy;
use App\Domain\Secretary\SecretarySkillCatalog;
use App\Models\BuriedTreasure;
use App\Models\MapCell;
use App\Models\MapChunk;
use App\Models\MapSpace;
use App\Models\Nation;
use App\Models\NationCapital;
use App\Services\MapCellPresenter;
use DomainException;
use Illuminate\Database\Eloquent\Collection;

final class MapChunkService
{
    public function __construct(
        private readonly MapCellPresenter $presenter,
        private readonly SurfaceVisibilityService $visibility,
        private readonly BuriedTreasureRevealResolver $treasureReveals,
        private readonly SecretaryTurnService $secretaries,
        private readonly SecretaryDemographicPolicy $demographics,
        private readonly UndergroundFacilityBenefits $undergroundBenefits,
        private readonly CurrentMonsterDefinitionResolver $currentMonsterDefinitions,
    ) {}

    /** @return array<string, mixed> */
    public function present(MapSpace $mapSpace, int $chunkX, int $chunkY, ?int $viewerNationId): array
    {
        [$mapSpace, $chunk, $cells] = $this->readChunk($mapSpace, $chunkX, $chunkY);

        $world = $mapSpace->world()->with('rulesetVersion')->firstOrFail();
        $rulesetSettings = $world->rulesetVersion->settings;
        $this->currentMonsterDefinitions->applyAll(
            $cells->map(fn (MapCell $cell) => $cell->monsterOccupancy?->monster)->filter(),
            $world->rulesetVersion,
        );
        $populationMaximums = null;
        $settlement = $rulesetSettings['turn_processing']['settlement'];
        $ownedSettlements = $cells->filter(static fn (MapCell $cell): bool => $viewerNationId !== null
            && $cell->owner_nation_id === $viewerNationId
            && in_array($cell->facility?->key, $settlement['population_facility_keys'], true));
        if ($ownedSettlements->isNotEmpty()) {
            $level = 0;
            $natural = $settlement['ordinary_maximum_population'];
            $attraction = $settlement['attraction_maximum_population'];
            if ($this->demographics->enabled($rulesetSettings)) {
                $levels = $this->secretaries->currentSkillLevels(Nation::query()->findOrFail($viewerNationId), $world->rulesetVersion);
                $level = $levels[SecretarySkillCatalog::DECLINING_BIRTHRATE_POLICY];
                $natural = $this->demographics->naturalMaximum($rulesetSettings, $natural, $level);
                $attraction = $this->demographics->attractionMaximum($rulesetSettings, $attraction, $level);
            }
            $capital = $this->demographics->capitalMaximum($rulesetSettings, $level);
            if ($ownedSettlements->contains(static fn (MapCell $cell): bool => $cell->facility?->key === 'capital')) {
                $capital += $this->undergroundBenefits->capitalMaximumBonus((int) $viewerNationId);
            }
            $populationMaximums = compact('natural', 'attraction', 'capital');
        }
        $currentTurn = (int) $world->current_turn;
        $lifecycle = config('hakoniwa.ruleset.nation_lifecycle', []);
        $radius = is_int($lifecycle['dormant_protection_radius'] ?? null)
            ? $lifecycle['dormant_protection_radius'] : 0;
        $theme = is_string($lifecycle['dormant_visual_theme'] ?? null)
            ? $lifecycle['dormant_visual_theme'] : null;
        $visibleCoordinates = $this->visibility->visibleCoordinates($mapSpace, $cells, $viewerNationId);
        $treasureCellIds = [];
        if ($viewerNationId !== null && $cells->isNotEmpty()) {
            $visibleCellIds = $cells->filter(static fn (MapCell $cell): bool => isset(
                $visibleCoordinates[$cell->x.':'.$cell->y],
            ))->modelKeys();
            $treasures = BuriedTreasure::query()
                ->where('world_id', $mapSpace->world_id)
                ->whereIn('map_cell_id', $cells->modelKeys())
                ->where('state', BuriedTreasure::STATE_ACTIVE)
                ->orderBy('id')
                ->get();
            $treasureCellIds = $treasures->whereIn('map_cell_id', $visibleCellIds)
                ->mapWithKeys(static fn (BuriedTreasure $treasure): array => [
                    (int) $treasure->map_cell_id => true,
                ])->all();
            $remoteTreasures = $treasures->whereNotIn('map_cell_id', $visibleCellIds);
            $treasureCellIds += $this->treasureReveals->remoteVisibleCellIds(
                $world,
                $viewerNationId,
                $remoteTreasures,
                $rulesetSettings['ocean_loop']['buried_treasure'] ?? [],
            );
        }
        $dormantCapitals = NationCapital::query()
            ->join('nations', 'nations.id', '=', 'nation_capitals.nation_id')
            ->where('nations.world_id', $mapSpace->world_id)->where('nations.state', 'dormant')
            ->orderBy('nation_capitals.nation_id')->get(['nation_capitals.x', 'nation_capitals.y']);
        $presentedCells = $cells->map(fn (MapCell $cell): array => $this->presenter->present(
            $cell,
            $viewerNationId,
            $currentTurn,
            $dormantCapitals->contains(fn (NationCapital $capital): bool => (new GridCoordinate($capital->x, $capital->y))
                ->distanceTo(new GridCoordinate($cell->x, $cell->y)) <= $radius)
                ? $theme : null,
            isset($visibleCoordinates[$cell->x.':'.$cell->y]),
            $rulesetSettings,
            isset($treasureCellIds[$cell->id]),
            $populationMaximums,
        ))->values();
        $representationVersion = hash('sha256', json_encode($presentedCells, JSON_THROW_ON_ERROR));

        return [
            'world_id' => $mapSpace->world_id,
            'map_space_id' => $mapSpace->id,
            'chunk_x' => $chunkX,
            'chunk_y' => $chunkY,
            'chunk_size' => config('hakoniwa.ruleset.chunk_size'),
            'version' => $chunk === null ? 'empty' : $representationVersion,
            'state' => $chunk === null ? 'empty' : 'generated',
            'cells' => $presentedCells,
        ];
    }

    /** @return array{MapSpace, MapChunk|null, Collection<int, MapCell>} */
    private function readChunk(MapSpace $mapSpace, int $chunkX, int $chunkY): array
    {
        for ($attempt = 0; ; $attempt++) {
            $chunk = $mapSpace->chunks()->where('chunk_x', $chunkX)->where('chunk_y', $chunkY)->first();
            $cells = MapCell::query()
                ->where('map_space_id', $mapSpace->id)
                ->where('chunk_x', $chunkX)
                ->where('chunk_y', $chunkY)
                ->with([
                    'terrain',
                    'facility',
                    'monumentDefinition',
                    'monumentDesign',
                    'ownerNation:id,nation_number,name,capital_name',
                    'ship.nation:id,nation_number,name',
                    'ship.rulesetVersion:id,settings',
                    'monsterOccupancy.monster.definition',
                ])
                ->orderBy('y')
                ->orderBy('x')
                ->get();

            $bounds = $mapSpace->currentBounds();
            $expected = $bounds->cellCountWithinChunk($chunkX, $chunkY);
            $failure = match (true) {
                $chunk !== null && ($expected === 0 || $cells->count() !== $expected) => "MapSpace {$mapSpace->id} chunk ({$chunkX}, {$chunkY}) violates completed current-bounds coverage.",
                $chunk === null && $cells->isNotEmpty() => "MapSpace {$mapSpace->id} chunk ({$chunkX}, {$chunkY}) has cells without completion metadata.",
                default => null,
            };
            if ($failure === null) {
                return [$mapSpace, $chunk, $cells];
            }
            // Route model binding and the following reads can straddle an
            // atomic expansion. Retry only a changed published bounds value;
            // real coverage corruption under unchanged bounds still fails.
            $latest = $attempt === 0 ? $mapSpace->fresh() : null;
            if (! $latest instanceof MapSpace || $bounds->equals($latest->currentBounds())) {
                throw new DomainException($failure);
            }
            $mapSpace = $latest;
        }
    }
}
