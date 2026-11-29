<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Church\UpdateChurchSettingsRequest;
use App\Http\Resources\ChurchSettingsResource;
use App\Support\AuditTrail;
use App\Support\CurrentChurch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ChurchSettingsController extends Controller
{
    public function show(CurrentChurch $currentChurch): ChurchSettingsResource
    {
        return new ChurchSettingsResource($currentChurch->church());
    }

    public function update(
        UpdateChurchSettingsRequest $request,
        CurrentChurch $currentChurch
    ): ChurchSettingsResource {
        $church = $currentChurch->church();
        $settings = $request->safe()->except(['logo', 'remove_logo']);
        $logoPath = null;
        $removeLogo = $request->boolean('remove_logo');

        if ($request->hasFile('logo')) {
            $logoPath = $request->file('logo')->store('church-logos', 'public');

            if ($logoPath === false) {
                throw new \RuntimeException('The church logo could not be saved.');
            }

            $settings['logo_path'] = $logoPath;
        } elseif ($removeLogo) {
            $settings['logo_path'] = null;
        }

        try {
            $oldLogoPath = DB::transaction(function () use ($church, $settings) {
                $locked = $church->newQuery()->whereKey($church->id)->lockForUpdate()->firstOrFail();
                $previousLogo = $locked->logo_path;
                $locked->fill($settings);
                $after = $locked->getDirty();
                if ($after === []) {
                    return $previousLogo;
                }

                $before = array_intersect_key($locked->getOriginal(), $after);
                $locked->save();
                if (array_key_exists('logo_path', $after)) {
                    $before['has_logo'] = $previousLogo !== null;
                    $after['logo_action'] = $after['logo_path'] === null
                        ? 'removed'
                        : ($previousLogo === null ? 'added' : 'replaced');
                    unset($before['logo_path'], $after['logo_path']);
                }
                AuditTrail::record('church.settings_updated', $locked, $before, $after);

                return $previousLogo;
            });
        } catch (\Throwable $exception) {
            if ($logoPath) {
                Storage::disk('public')->delete($logoPath);
            }
            throw $exception;
        }

        if ($oldLogoPath && ($request->hasFile('logo') || $removeLogo)) {
            if (! Storage::disk('public')->delete($oldLogoPath)) {
                Log::warning('A replaced church logo could not be deleted.', [
                    'church_id' => $church->id,
                    'logo_path' => $oldLogoPath,
                ]);
            }
        }

        return new ChurchSettingsResource($church->refresh());
    }
}
