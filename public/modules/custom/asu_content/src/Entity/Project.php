<?php

namespace Drupal\asu_content\Entity;

use Drupal\node\Entity\Node;
use Drupal\user\UserInterface;
use Drupal\user\Entity\User;
use Drupal\asu_api\Api\BackendApi\Request\ApplicationLotteryResult;

/**
 * Class for node's project bundle.
 */
class Project extends Node {

  /**
   * Load a project by its UUID.
   *
   * @param string $uuid
   *   The project entity UUID.
   *
   * @return \Drupal\asu_content\Entity\Project|null
   *   The project entity, or NULL if not found.
   */
  public static function loadByUuid(string $uuid): ?Project {
    $nodes = \Drupal::entityTypeManager()
      ->getStorage('node')
      ->loadByProperties([
        'type' => 'project',
        'uuid' => $uuid,
      ]);
    $project = $nodes ? reset($nodes) : NULL;
    return $project instanceof Project ? $project : NULL;
  }

  /**
   * Get apartment entities.
   *
   * @return mixed
   *   Array of apartment nodes.
   */
  public function getApartmentEntities() {
    return $this->field_apartments->referencedEntities();
  }

  /**
   * Check if application period is in future, ongoing or finished.
   *
   * @param string $period
   *   'Before' to check if application period is in future
   *   'Now' to check if application period is ongoing
   *   'After' if application period is in the past.
   *
   * @return bool
   *   Is application period.
   */
  public function isApplicationPeriod(string $period = 'now'): bool {
    $startTime = $this->getApplicationTimestamp('field_application_start_time');
    $endTime = $this->getApplicationTimestamp('field_application_end_time');
    if ($startTime === NULL || $endTime === NULL) {
      return FALSE;
    }
    $now = \Drupal::time()->getCurrentTime();

    $value = FALSE;
    switch ($period) {
      case "after":
        $value = $now >= $endTime;
        break;

      case "now":
        $value = $now >= $startTime && $now < $endTime;
        break;

      case "before":
        $value = $now < $startTime;
        break;
    }
    return $value;
  }

  /**
   * Get the earliest application start or end time after the request time.
   *
   * @return int|null
   *   Unix timestamp, or NULL if there is no future boundary.
   */
  public function getNextApplicationBoundary(): ?int {
    $now = \Drupal::time()->getRequestTime();
    $boundaries = array_filter([
      $this->getApplicationTimestamp('field_application_start_time'),
      $this->getApplicationTimestamp('field_application_end_time'),
    ], static fn (?int $time): bool => $time !== NULL && $time > $now);

    return $boundaries ? min($boundaries) : NULL;
  }

  /**
   * Get the timestamp of an application time field stored in UTC.
   *
   * @param string $field
   *   Datetime field name.
   *
   * @return int|null
   *   Unix timestamp, or NULL if the value is empty or invalid.
   */
  private function getApplicationTimestamp(string $field): ?int {
    $value = $this->get($field)->value;
    // An empty string would be parsed as the current time.
    $timestamp = $value ? strtotime($value . ' UTC') : FALSE;

    return $timestamp === FALSE ? NULL : $timestamp;
  }

  /**
   * Whether or not project accepts applications after `application_end_time`.
   *
   * @return bool
   *   whether or not project accepts applications after application_end_time
   */
  public function getCanApplyAfterwards(): string {
    $field_can_apply_afterwards = $this->get('field_can_apply_afterwards');
    if ($field_can_apply_afterwards->isEmpty()) {
      return "";
    }

    return $field_can_apply_afterwards->value;
  }

  /**
   * Get ownership type entity reference as string.
   *
   * @return string
   *   Hitas or haso.
   */
  public function getOwnershipType(): string {
    if ($this->get('field_ownership_type')->isEmpty()) {
      return '';
    }
    $type = $this->field_ownership_type->referencedEntities()[0]->getName() ?? '';
    return strtolower($type);
  }

  /**
   * Get the application url for this project.
   *
   * Return `application/add/...`-url if application period is ongoing and
   * apartment_state_of_sale is `'OPEN_FOR_APPLICATIONS'`
   * or if application period has passed if its a HASO project
   * and after-applications are enabled.
   * Also returns the application URL for HITAS projects with
   * `FREE_FOR_RESERVATIONS` apartments when `field_can_apply_afterwards` is on.
   *
   * Return `contact/apply_for_free_apartment...`-url if
   * apartment_state_of_sale is `'FREE_FOR_RESERVATIONS'`
   * and after-apply isnt enabled
   *
   * @param string|null $apartmentId
   *   The apartment number (e.g. B12) for contact-form links, or NULL.
   * @param string|null $apartmentStateOfSale
   *   Apartment state of sale machine name (any case), or NULL.
   * @param int|null $apartmentNodeId
   *   Apartment node id appended as ?apartment= for reservation form links.
   *
   * @return string
   *   Application url.
   */
  public function getApplicationUrl($apartmentId = NULL, $apartmentStateOfSale = NULL, $apartmentNodeId = NULL): string {
    $baseurl = $this->getBaseUrl();
    $langcode = \Drupal::languageManager()->getDefaultLanguage()->getId();
    $baseurl = $baseurl . '/' . $langcode;
    $apartmentType = '';
    if ($apartmentStateOfSale) {
      $apartmentStateOfSale = strtoupper($apartmentStateOfSale);
    }
    $isFreeForReservations = $apartmentStateOfSale == 'FREE_FOR_RESERVATIONS';

    if (isset($this->field_ownership_type->referencedEntities()[0])) {
      $apartmentType = strtolower($this->field_ownership_type->referencedEntities()[0]->getName());
    }

    $addToApplicationUrl = sprintf('%s/application/add/%s/%s', $baseurl, $apartmentType, $this->id());
    if ($this->isApplicationPeriod() || $this->isApplicationPeriod('before')) {
      return $apartmentType === '' ? '' : $addToApplicationUrl;
    }

    if ($isFreeForReservations && $this->getCanApplyAfterwards() == FALSE) {
      return $this->getContactUrl($apartmentId);
    }

    if ($this->isApplicationPeriod('after') && $this->getCanApplyAfterwards() == TRUE) {
      return $this->getPostPeriodApplicationUrl(
        $addToApplicationUrl,
        $apartmentId,
        $isFreeForReservations,
        $apartmentNodeId
      );
    }
    return '';
  }

  /**
   * Build application URL after the application period has ended.
   *
   * @param string $addToApplicationUrl
   *   Base /application/add/{type}/{id} URL.
   * @param string|null $apartmentId
   *   Apartment number for contact-form links.
   * @param bool $isFreeForReservations
   *   Whether apartment state is FREE_FOR_RESERVATIONS.
   * @param int|null $apartmentNodeId
   *   Apartment node id for reservation preselection.
   *
   * @return string
   *   Application or contact URL.
   */
  private function getPostPeriodApplicationUrl(
    string $addToApplicationUrl,
    $apartmentId,
    bool $isFreeForReservations,
    $apartmentNodeId,
  ): string {
    $ownershipType = $this->getOwnershipType();
    if ($ownershipType == 'haso') {
      return $addToApplicationUrl;
    }
    if ($ownershipType == 'hitas' && $isFreeForReservations) {
      if ($apartmentNodeId !== NULL) {
        return $addToApplicationUrl . '?apartment=' . (int) $apartmentNodeId;
      }
      return $addToApplicationUrl;
    }
    return $this->getContactUrl($apartmentId);
  }

  /**
   * Returns the base URL for building absolute links.
   *
   * Uses ASU_ASUNTOTUOTANTO_URL when set to avoid internal hostnames in URLs
   * when requests arrive via proxy or internal routing.
   *
   * @return string
   *   The base URL (scheme + host, no trailing slash).
   */
  private function getBaseUrl(): string {
    $baseUrl = getenv('ASU_ASUNTOTUOTANTO_URL');
    if ($baseUrl) {
      return rtrim($baseUrl, '/');
    }
    $request = \Drupal::request();

    return $request ? $request->getSchemeAndHttpHost() : '';
  }

  /**
   * Get the contact url for this project.
   *
   * @param string|null $apartmentNumber
   *   The apartment number (e.g. B12), not the Drupal node ID.
   *
   * @return string
   *   Application url.
   */
  public function getContactUrl(?string $apartmentNumber = NULL): string {
    $baseurl = $this->getBaseUrl();
    $langcode = \Drupal::languageManager()->getDefaultLanguage()->getId();
    $baseurl = $baseurl . '/' . $langcode;
    $queryParameter = $apartmentNumber
      ? '?apartment=' . rawurlencode($apartmentNumber) . '&project=' . $this->id()
      : '?project=' . $this->id();
    return sprintf('%s/contact/apply_for_free_apartment%s', $baseurl, $queryParameter);
  }

  /**
   * Get the amount of applications on any apartment on this project.
   *
   * @return int[]
   *   Apartment_id => amount of applications.
   */
  public function getApartmentApplicationCounts(): array {
    $database = \Drupal::database();
    $query = $database->select('asu_application', 'a');
    $query->leftJoin('asu_application__apartment', 'b', 'a.id = b.entity_id');
    $query->condition('a.project_id', $this->id());
    $query->condition('a.field_locked', 1);
    $query->fields('b', ['apartment_id']);
    $applications = $query->execute()->fetchAll();

    $count = [];
    foreach ($applications as $application) {
      $id = $application->apartment_id;
      $count[$id] = isset($count[$id]) ? $count[$id] + 1 : 1;
    }

    return $count;
  }

  /**
   * Can project be archived.
   *
   * Project can be archived after all apartments are sold.
   *
   * @return bool
   *   Can project be archived.
   */
  public function isArchievable(): bool {
    /** @var Apartment $apartment */
    foreach ($this->getApartmentEntities() as $apartment) {
      if (!$apartment->isSold()) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Get reservations the given user has for the project's apartments.
   *
   * @param int $userId
   *   Id of the user to check.
   *
   * @return array
   *   reservations
   */
  public function getUserReservations($userId): array {
    $user = User::load(\Drupal::currentUser()->id());

    // Fetch reservations for this project.
    $request = new ApplicationLotteryResult($this->uuid());
    $request->setSender($user);
    $backendApi = \Drupal::service('asu_api.backendapi');

    try {
      $userReservations = $backendApi
        ->send($request)
        ->getContent();
      if (!$userReservations) {
        return [];
      }
      return $userReservations;
    }
    catch (\Exception $e) {
      \Drupal::logger('asu_application')->error('Error when fetching reservations for user #' . $userId);
      return [];
    }

    return $userReservations;
  }

  /**
   * Checks if the given user has a reservation with the state 'offered'.
   *
   * 'offer_accepted' or 'sold' on the project.
   *
   * @param int $userId
   *   Id of the user to check.
   *
   * @return bool
   *   If user has a reservation with those states.
   */
  public function getUserHasReservedOrSoldApartments($userId): bool {
    $userHasReservedOrSoldApartment = FALSE;
    $userReservations = $this->getUserReservations($userId);
    $states = ['offered', 'offer_accepted', 'sold'];

    // phpcs:ignore
    foreach ($userReservations as $key => $reservation) {

      if (in_array($reservation['state'], $states)) {
        $userHasReservedOrSoldApartment = TRUE;
      }
    }
    return $userHasReservedOrSoldApartment;
  }

  /**
   * Get project sales person information.
   *
   * @return \Drupal\user\Entity\User
   *   Userinterface.
   */
  public function getSalesPerson(): ?UserInterface {
    $user_field = $this->get('field_salesperson');
    if ($user_field->isEmpty()) {
      return NULL;
    }

    return $user_field->referencedEntities()[0];
  }

}
