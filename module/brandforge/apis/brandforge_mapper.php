<?php
/**
 * Builds Godmode API request payloads from Blesta data.
 *
 * Ported from the WHMCS module's BrandForge\Mapper
 * (brandforge-reseller-whmcs-module/modules/servers/brandforge/lib/Mapper.php).
 *
 * Field names match the actual Godmode API contract (verified 2026-07-20 on
 * the WHMCS side):
 *  - create   : flat body, plan_code = slug from provision/packages
 *  - lifecycle: service_id (Godmode's UUID for the provisioned account)
 *  - change   : service_id + plan_code (slug of the new plan)
 *
 * Blesta identifiers (see billingFields()), the counterpart of the WHMCS
 * module's whmcs_client_id / whmcs_service_id, as agreed with Godmode:
 *  - blesta_client_id : the Blesta client ID (stored on the end client)
 *  - subscription_id  : the Blesta service ID, when known. Stored on the
 *                       plan; a retried call with the same value returns
 *                       the existing plan instead of adding another.
 * create also sends the client's contact and locale fields (country,
 * address1, address2, city, state, postcode, phonenumber, language).
 */
class BrandforgeMapper
{
    /**
     * POST /api/godmode/v1/provision/create
     *
     * @param array  $clientDetails ['email','first_name','last_name','company_name'] — from the Clients model
     * @param string $planCode      Godmode slug (package meta 'plan_code')
     * @param string $password      The client's Blesta account password, if available, so Godmode can
     *                              provision the BrandForge account with matching credentials. Optional —
     *                              Blesta does not hand a module the client's plaintext password the way
     *                              WHMCS's $params['password'] did; leave blank if unavailable and let
     *                              Godmode/BrandForge issue its own credential (e.g. via SSO-only access).
     */
    public static function createAccountPayload(
        array $clientDetails,
        string $planCode,
        string $password = '',
        ?int $blestaClientId = null,
        ?int $blestaServiceId = null
    ): array {
        $payload = [
            'email' => $clientDetails['email'] ?? '',
            'first_name' => $clientDetails['first_name'] ?? '',
            'last_name' => $clientDetails['last_name'] ?? '',
            'company_name' => $clientDetails['company_name'] ?? '',
            'plan_code' => $planCode,
            'password' => $password,
        ];

        // Contact and locale fields, under the names Godmode reads (the
        // WHMCS-style ones). Blank values are left out so Godmode falls back
        // to its own defaults (e.g. locale and timezone from the country).
        $optional = [
            'country' => strtoupper(trim((string) ($clientDetails['country'] ?? ''))),
            'address1' => $clientDetails['address1'] ?? '',
            'address2' => $clientDetails['address2'] ?? '',
            'city' => $clientDetails['city'] ?? '',
            'state' => $clientDetails['state'] ?? '',
            'postcode' => $clientDetails['postcode'] ?? '',
            'phonenumber' => $clientDetails['phonenumber'] ?? '',
            'language' => $clientDetails['language'] ?? '',
        ];
        foreach ($optional as $key => $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                $payload[$key] = $value;
            }
        }

        return $payload + self::billingFields($blestaClientId, $blestaServiceId);
    }

    /**
     * Blesta identifiers sent alongside create/add_plan. IDs that are not
     * known (null or not positive) are left out rather than sent empty.
     */
    public static function billingFields(?int $blestaClientId, ?int $blestaServiceId): array
    {
        $fields = [];
        if ($blestaClientId !== null && $blestaClientId > 0) {
            $fields['blesta_client_id'] = (string) $blestaClientId;
        }
        if ($blestaServiceId !== null && $blestaServiceId > 0) {
            $fields['subscription_id'] = (string) $blestaServiceId;
        }
        return $fields;
    }

    /**
     * POST /api/godmode/v1/provision/suspend
     * POST /api/godmode/v1/provision/unsuspend
     * POST /api/godmode/v1/provision/terminate
     */
    public static function servicePayload(string $godmodeServiceId): array
    {
        return ['service_id' => $godmodeServiceId];
    }

    /**
     * POST /api/godmode/v1/provision/change_package
     *
     * Not called by this module's changeServicePackage() — change_package
     * replaces EVERY active plan on the account, not just one, which is
     * unsafe once a customer can hold more than one package. The module
     * composes addPlan() + terminatePlan() for a single-plan swap instead.
     * Kept here since it's still a valid Godmode endpoint.
     */
    public static function changePackagePayload(string $godmodeServiceId, string $planCode): array
    {
        return [
            'service_id' => $godmodeServiceId,
            'plan_code' => $planCode,
        ];
    }

    /**
     * POST /api/godmode/v1/provision/suspend_plan
     * POST /api/godmode/v1/provision/unsuspend_plan
     * POST /api/godmode/v1/provision/terminate_plan
     *
     * @param string $godmodeServiceId The ACCOUNT's service_id — shared by every package a customer
     *                                 holds, not specific to any one Blesta service.
     * @param string $planCode         The one plan_code this call acts on.
     */
    public static function planPayload(string $godmodeServiceId, string $planCode): array
    {
        return [
            'service_id' => $godmodeServiceId,
            'plan_code' => $planCode,
        ];
    }

    /**
     * POST /api/godmode/v1/provision/add_plan
     *
     * Used both when a customer's second-or-later package attaches to their
     * existing account, and for the "new plan" half of a package-change
     * swap (see changeServicePackage() in brandforge.php).
     *
     * Pass $blestaServiceId ONLY for a new Blesta service. Never pass it on a
     * package-change swap: Godmode treats a repeated subscription_id as a
     * retry and returns the existing (old) plan instead of adding the new
     * one, and the swap's terminate_plan would then remove the customer's
     * only plan.
     */
    public static function addPlanPayload(
        string $godmodeServiceId,
        string $planCode,
        ?int $blestaClientId = null,
        ?int $blestaServiceId = null
    ): array {
        return [
            'service_id' => $godmodeServiceId,
            'plan_code' => $planCode,
        ] + self::billingFields($blestaClientId, $blestaServiceId);
    }
}
