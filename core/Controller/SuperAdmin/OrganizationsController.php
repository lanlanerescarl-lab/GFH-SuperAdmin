<?php

declare(strict_types=1);

namespace Gfh\Core\Controller\SuperAdmin;

use Gfh\Core\Auth\StaffUser;
use Gfh\Core\Http\HttpException;
use Gfh\Core\Http\Request;
use Gfh\Core\Http\Response;
use Gfh\Core\Service\SuperAdminProvisioningService;

/**
 * Organizations list, detail, registration form, setup status, and activation (/superadmin/organizations).
 * List and detail require organizations:view; registration, setup, and activation require organizations:edit (PM.1, PM.2).
 */
final class OrganizationsController extends SuperAdminPageController
{
    public function index(Request $request): Response
    {
        $staff = $this->authorize($request, 'organizations', 'view');
        $query = $request->query();
        $search = is_string($query['q'] ?? null) ? $query['q'] : null;
        $status = is_string($query['status'] ?? null) ? $query['status'] : null;

        $listing = $this->services->superAdminOrganizationQueries()->list($staff, $search, $status);

        return $this->render($request, $staff, 'organizations', 'organizations', [
            'items' => $listing['items'],
            'counts' => $listing['counts'],
            'hasAny' => $listing['has_any'],
            'filters' => $listing['filters'],
            'canEdit' => $this->can($staff, 'organizations', 'edit'),
        ]);
    }

    public function newForm(Request $request): Response
    {
        $staff = $this->authorize($request, 'organizations', 'edit');

        return $this->renderNewForm($request, $staff, self::emptyRegistrationInput(), [], false, 200);
    }

    public function create(Request $request): Response
    {
        $staff = $this->authorize($request, 'organizations', 'edit');

        $rawFeatures = $request->input('features', []);
        $selectedFeatures = [];
        if (is_array($rawFeatures)) {
            foreach ($rawFeatures as $feature) {
                if (is_string($feature) && trim($feature) !== '') {
                    $selectedFeatures[] = trim($feature);
                }
            }
        }

        $rawBranding = $request->input('branding', []);
        $brandingInput = [];
        foreach (SuperAdminProvisioningService::BRANDING_KEYS as $key) {
            $val = is_array($rawBranding) ? ($rawBranding[$key] ?? '') : '';
            $brandingInput[$key] = is_string($val) ? $val : '';
        }

        // Safe non-secret input echoed back on validation failure; connection URLs are NEVER echoed.
        $safeInput = [
            'name' => $this->text($request, 'name'),
            'short_name' => $this->text($request, 'short_name'),
            'slug' => $this->text($request, 'slug'),
            'features' => $selectedFeatures,
            'branding' => $brandingInput,
        ];

        $serviceInput = $safeInput + [
            'branding' => is_array($rawBranding) ? $rawBranding : $rawBranding,
            'features' => $rawFeatures,
            'app_url' => $this->text($request, 'app_url'),
            'reader_url' => $this->text($request, 'reader_url'),
        ];

        try {
            $result = $this->services->superAdminProvisioning()->register($staff, $serviceInput);
        } catch (HttpException $exception) {
            if ($exception->status() === 403 || $exception->status() === 404) {
                throw $exception;
            }

            return $this->renderNewForm(
                $request,
                $staff,
                $safeInput,
                $this->errorsOf($exception, 'name'),
                true,
                $exception->status(),
            );
        }

        $organization = $result['organization'];
        $this->flash(
            $request,
            'ok',
            'Organization registered.',
            'The organization starts suspended until its database is migrated and it is activated.',
        );

        return Response::redirect(
            $request->basePath() . '/superadmin/organizations/' . rawurlencode($organization->slug) . '/setup',
        );
    }

    public function setup(Request $request): Response
    {
        $staff = $this->authorize($request, 'organizations', 'edit');
        $slug = (string) $request->param('slug', '');
        $this->services->organizationContractReader()->invalidate($slug);
        $setup = $this->services->superAdminProvisioning()->setupStatus($staff, $slug);

        return $this->render($request, $staff, 'organizations', 'organization-setup', [
            'setup' => $setup,
        ]);
    }

    public function activate(Request $request): Response
    {
        $staff = $this->authorize($request, 'organizations', 'edit');
        $slug = (string) $request->param('slug', '');
        $from = $this->text($request, 'from', 'setup');

        try {
            $activated = $this->services->superAdminProvisioning()->activate($staff, $slug);
        } catch (HttpException $exception) {
            if ($exception->status() === 403 || $exception->status() === 404) {
                throw $exception;
            }

            if ($from === 'detail') {
                $organization = $this->services->superAdminOrganizationQueries()->detail($staff, $slug);

                return $this->render($request, $staff, 'organizations', 'organization-detail', [
                    'organization' => $organization,
                    'canEdit' => true,
                    'activationError' => $exception->getMessage(),
                ], $exception->status());
            }

            $setup = $this->services->superAdminProvisioning()->setupStatus($staff, $slug);

            return $this->render($request, $staff, 'organizations', 'organization-setup', [
                'setup' => $setup,
                'activationError' => $exception->getMessage(),
            ], $exception->status());
        }

        $this->services->organizationContractReader()->invalidate($slug);

        $this->flash(
            $request,
            'ok',
            'Organization activated.',
            sprintf('%s (%s) is now active.', $activated['name'], $activated['slug']),
        );

        $target = $from === 'detail'
            ? $request->basePath() . '/superadmin/organizations/' . rawurlencode($activated['slug'])
            : $request->basePath() . '/superadmin/organizations/' . rawurlencode($activated['slug']) . '/setup';

        return Response::redirect($target);
    }

    public function show(Request $request): Response
    {
        $staff = $this->authorize($request, 'organizations', 'view');
        $slug = (string) $request->param('slug', '');
        $organization = $this->services->superAdminOrganizationQueries()->detail($staff, $slug);

        return $this->render($request, $staff, 'organizations', 'organization-detail', [
            'organization' => $organization,
            'canEdit' => $this->can($staff, 'organizations', 'edit'),
        ]);
    }

    /**
     * @param array<string, mixed>  $input
     * @param array<string, string> $errors
     */
    private function renderNewForm(
        Request $request,
        StaffUser $staff,
        array $input,
        array $errors,
        bool $reenterConnections,
        int $status,
    ): Response {
        $availableFeatures = $this->services->superAdminProvisioning()->availableFeatures($staff);

        return $this->render($request, $staff, 'organizations', 'organization-new', [
            'input' => $input,
            'errors' => $errors,
            'availableFeatures' => $availableFeatures,
            'reenterConnections' => $reenterConnections,
        ], $status);
    }

    /** @return array{name: string, short_name: string, slug: string, features: list<string>, branding: array<string, string>} */
    private static function emptyRegistrationInput(): array
    {
        $branding = [];
        foreach (SuperAdminProvisioningService::BRANDING_KEYS as $key) {
            $branding[$key] = '';
        }

        return [
            'name' => '',
            'short_name' => '',
            'slug' => '',
            'features' => [],
            'branding' => $branding,
        ];
    }
}