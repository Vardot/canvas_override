@canvas-override @drupal-cms @canvas @editor @exposed-slot
Feature: Canvas Override - content template with an exposed slot on Drupal CMS
  As a content editor on a content type whose template exposes a slot
  I want the Canvas editor to hold only this content's own slot components
  So that everything I publish from the editor shows on the page

  # Regression guard for https://git.drupalcode.org/project/canvas_override/-/work_items/3639157
  # The page always renders the template's own components around the exposed
  # slot. Copies of them in the per-content layout used to be editable in the
  # editor, and every change to a copy was saved and never shown.
  # tests/fixtures/exposed_slot_test_base (recipe and exposed-slot-test-content.php)
  # creates the Product page template and the three products used here.

  Background:
    Given I am a logged in user with the "Webmaster" user

  Scenario: A new per-content layout does not copy the template components
    Given I go to the "Exposed slot new content" content
    Then I should see "SHARED TEMPLATE MESSAGE"
    When I click the "node canvas override tab" element
    Then the Canvas editor should show 0 components
    And the Canvas editor preview should not show "SHARED TEMPLATE MESSAGE"

  Scenario: Stored copies of template components are left out of the editor and the page
    # The product was stored the way earlier versions seeded it: copies of the
    # template components, the shared message changed in the copy, plus a
    # message in the exposed slot and a block at the root.
    Given I go to the "Exposed slot existing content" content
    Then I should see "SHARED TEMPLATE MESSAGE"
    And I should see "PER-CONTENT SLOT MESSAGE"
    And I should not see "STALE COPY OF THE SHARED MESSAGE"
    When I click the "node canvas override tab" element
    Then the Canvas editor should show 2 components
    And the Canvas editor preview should show "PER-CONTENT SLOT MESSAGE"
    And the Canvas editor preview should not show "STALE COPY OF THE SHARED MESSAGE"
    And the Canvas editor preview should not show "SHARED TEMPLATE MESSAGE"

  Scenario: A component added in the editor shows on the page inside the template
    Given I watch the Canvas publish API calls
    And I go to the "Exposed slot editor content" content
    And I click the "node canvas override tab" element
    And the Canvas editor should show 0 components
    When I add the "Powered by Drupal" component in the Canvas editor
    And I publish the Canvas page changes through the editor
    Then the Canvas publish API call should have succeeded
    When I go to the "Exposed slot editor content" content
    Then I should see "SHARED TEMPLATE MESSAGE"
    And I should see "Powered by" in the "main" element

  Scenario: Canvas Override stays on while the content template exposes a slot
    # Regression guard for https://git.drupalcode.org/project/canvas_override/-/work_items/3639159
    # Canvas renders an exposed slot on content only with Canvas Override, so
    # turning it off used to give a 500 on every product.
    When I disable Canvas Override on the "product_page" content type
    Then I should see "Canvas Override cannot be turned off while these content templates expose a slot: node.product_page.full."
    When I am on "/admin/structure/types/manage/product_page"
    Then the "canvas override enable checkbox checked" element should have a count of 1
    When I go to the "Exposed slot new content" content
    Then I should see "SHARED TEMPLATE MESSAGE"
