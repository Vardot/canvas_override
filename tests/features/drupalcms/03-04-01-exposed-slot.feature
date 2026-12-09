@canvas-override @drupal-cms @canvas @editor @exposed-slot
Feature: Canvas Override - content template with an exposed slot on Drupal CMS
  As a content editor on a content type whose template exposes a slot
  I want Canvas to edit and show this content's own slot components
  So that Canvas Override and Canvas exposed slots work side by side

  # Canvas 1.14 stores, edits and renders an exposed slot in its own
  # canvas_slot_ field. Canvas Override steps aside for such a template, and a
  # per-content layout stored in field_canvas_layout no longer shows.
  # tests/fixtures/exposed_slot_test_base (recipe and exposed-slot-test-content.php)
  # creates the Product page template and the three products used here.

  Background:
    Given I am a logged in user with the "Webmaster" user

  Scenario: A new per-content layout does not copy the template components
    Given I go to the "Exposed slot new content" content
    Then I should see "SHARED TEMPLATE MESSAGE"
    When I click the "node canvas override tab" element
    Then the Canvas editor should show 0 components
    And the Canvas editor preview should show "SHARED TEMPLATE MESSAGE"

  Scenario: A stored per-content layout is left out of the editor and the page
    # The product has a message and a block in its slot field, and a layout in
    # field_canvas_layout stored the way earlier versions seeded it, with the
    # shared message changed in the copy.
    Given I go to the "Exposed slot existing content" content
    Then I should see "SHARED TEMPLATE MESSAGE"
    And I should see "PER-CONTENT SLOT MESSAGE"
    And I should not see "STALE COPY OF THE SHARED MESSAGE"
    When I click the "node canvas override tab" element
    Then the Canvas editor should show 2 components
    And the Canvas editor preview should show "PER-CONTENT SLOT MESSAGE"
    And the Canvas editor preview should not show "STALE COPY OF THE SHARED MESSAGE"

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

  Scenario: Canvas Override can be turned off while the content template exposes a slot
    # Canvas renders the exposed slot without Canvas Override.
    When I disable Canvas Override on the "product_page" content type
    Then I should not see "Canvas Override cannot be turned off"
    When I go to the "Exposed slot existing content" content
    Then I should see "SHARED TEMPLATE MESSAGE"
    And I should see "PER-CONTENT SLOT MESSAGE"
    When I enable Canvas Override on the "product_page" content type
    And I go to the "Exposed slot new content" content
    Then I should see "SHARED TEMPLATE MESSAGE"
