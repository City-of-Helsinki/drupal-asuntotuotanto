<?php

declare(strict_types=1);

namespace Drupal\asu_application\Notification;

/**
 * Shared mail line builder for application message notifications.
 */
trait ApplicationMessageNotificationMailTrait {

  /**
   * Builds translated message lines for notification emails.
   *
   * @return string[]
   *   Mail body lines.
   */
  private function buildApplicationMessageNotificationLines(
    string $langcode,
    string $projectLabel,
    int $applicationId,
    string $senderName,
    string $mailBody,
    string $threadUrl = '',
  ): array {
    $lines = [
      (string) $this->t('You have received a new message in the application service.', [], ['langcode' => $langcode]),
      (string) $this->t('This is an automated message. Please do not reply to this email.', [], ['langcode' => $langcode]),
      '',
      (string) $this->t('Project: @project', ['@project' => $projectLabel !== '' ? $projectLabel : '-'], ['langcode' => $langcode]),
      (string) $this->t('Application ID: @id', ['@id' => (string) $applicationId], ['langcode' => $langcode]),
      (string) $this->t('Sender: @name', ['@name' => $senderName], ['langcode' => $langcode]),
      '',
      (string) $this->t('Message content:', [], ['langcode' => $langcode]),
      '',
      $mailBody,
      '',
    ];

    if ($threadUrl !== '') {
      $lines[] = (string) $this->t('Open chat: @url', ['@url' => $threadUrl], ['langcode' => $langcode]);
    }

    return $lines;
  }

  /**
   * Removes attachment helper lines from email body text.
   */
  private function sanitizeBodyForNotification(string $body): string {
    $rawLines = preg_split('/\R/u', $body) ?: [];
    $sanitizedLines = [];
    $skipAttachmentUrl = FALSE;

    foreach ($rawLines as $line) {
      $trimmed = trim($line);
      if ($trimmed === '') {
        $sanitizedLines[] = '';
        continue;
      }

      if (str_starts_with($trimmed, 'Attachment:')) {
        $skipAttachmentUrl = FALSE;
        continue;
      }

      if (str_starts_with($trimmed, 'Open attachment:')) {
        $skipAttachmentUrl = TRUE;
        continue;
      }

      if ($skipAttachmentUrl && preg_match('/^https?:\/\//i', $trimmed)) {
        $skipAttachmentUrl = FALSE;
        continue;
      }

      $skipAttachmentUrl = FALSE;
      $sanitizedLines[] = $line;
    }

    $result = trim(implode("\n", $sanitizedLines));

    return $result === '' ? $body : $result;
  }

}
