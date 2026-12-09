<?php

declare(strict_types=1);

namespace Drupal\canvas_override\Controller;

use Drupal\canvas\AutoSave\AutoSaveManager;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * HTMX endpoint that resets a node's per-content Canvas layout.
 *
 * The "Reset Canvas layout" local task posts here through HTMX after the user
 * accepts the hx-confirm prompt (see CanvasOverrideHooks::menuLocalTasksAlter()).
 * The reset runs, a status message is set, and an HX-Redirect header sends the
 * browser back to the content - so there is no dialog chrome to theme. Without
 * JavaScript the local task instead opens the standalone confirmation form
 * (CanvasResetConfirmForm).
 */
final class CanvasResetController extends ControllerBase {

  /**
   * Clears the per-content Canvas layout and redirects back to the content.
   */
  public function reset(NodeInterface $node): Response {
    $node_type = $this->entityTypeManager()->getStorage('node_type')->load($node->bundle());
    if (!$node_type instanceof NodeTypeInterface || !$node_type->getThirdPartySetting('canvas_override', 'enabled', FALSE)) {
      throw new NotFoundHttpException();
    }

    $node = self::latestRevision($node);
    if ($node->hasField(\CANVAS_OVERRIDE_FIELD_NAME)) {
      // With no per-content layout stored, the content already uses the
      // shared template: saving would only add an empty revision that looks
      // like a reset in the history. The pending auto-save is still dropped.
      if (!$node->get(\CANVAS_OVERRIDE_FIELD_NAME)->isEmpty()) {
        $node->set(\CANVAS_OVERRIDE_FIELD_NAME, NULL);
        // Record the reset as its own revision so the previous layout stays
        // in the node's revision history instead of being overwritten in place.
        $node->setNewRevision(TRUE);
        $node->setRevisionLogMessage('Canvas layout reset to the shared default template.');
        $node->setRevisionUserId((int) $this->currentUser()->id());
        $node->setRevisionCreationTime(\Drupal::time()->getRequestTime());
        $node->save();
      }
      // Drop any pending Canvas auto-save: it holds a full snapshot of the
      // node including the old layout, so publishing it later would silently
      // restore what was just reset.
      \Drupal::service(AutoSaveManager::class)->delete($node);
      $this->messenger()->addStatus($this->t('Canvas layout reset to the shared default template.'));
    }

    // Tell HTMX to navigate the browser to the content, where the status
    // message renders on the next page load.
    $url = Url::fromRoute('entity.node.canonical', ['node' => $node->id()])->toString();
    $response = new Response('', Response::HTTP_NO_CONTENT);
    $response->headers->set('HX-Redirect', $url);
    return $response;
  }

  /**
   * Returns the revision a reset applies to: the latest one.
   *
   * The route loads the default revision. Saving that as a new revision while
   * a newer one is pending (a draft under content moderation) would make the
   * reset the latest revision and leave the draft behind it, out of the
   * moderation flow. The reset goes on top of the latest revision instead, in
   * the same language, and keeps its moderation state; the published revision
   * keeps its layout until the draft is published.
   *
   * With Workspaces the latest revision in storage can belong to another
   * workspace than the active one (Live included). The routed node is then
   * the active workspace's revision, and it is used.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The routed node.
   *
   * @return \Drupal\node\NodeInterface
   *   The latest revision in the node's language, or the node itself when it
   *   is the latest revision.
   */
  public static function latestRevision(NodeInterface $node): NodeInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    if (!$storage instanceof RevisionableStorageInterface || $node->isNew()) {
      return $node;
    }
    $latest_id = $storage->getLatestRevisionId($node->id());
    if ($latest_id === NULL || (int) $latest_id === (int) $node->getRevisionId()) {
      return $node;
    }
    $latest = $storage->loadRevision($latest_id);
    if (!$latest instanceof NodeInterface || !self::inActiveWorkspace($latest)) {
      return $node;
    }
    $langcode = $node->language()->getId();
    return $latest->hasTranslation($langcode) ? $latest->getTranslation($langcode) : $latest;
  }

  /**
   * Whether a revision belongs to the active workspace, or Live when none.
   *
   * @param \Drupal\node\NodeInterface $revision
   *   A node revision.
   *
   * @return bool
   *   TRUE without Workspaces, or when the revision's workspace is the active
   *   one.
   */
  private static function inActiveWorkspace(NodeInterface $revision): bool {
    if (!\Drupal::hasService('workspaces.manager') || !$revision->hasField('workspace')) {
      return TRUE;
    }
    $manager = \Drupal::service('workspaces.manager');
    $active = $manager->hasActiveWorkspace() ? $manager->getActiveWorkspace()->id() : NULL;
    return $revision->get('workspace')->target_id === $active;
  }

}
