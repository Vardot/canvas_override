@canvas-override @canvas @editor @publish
Feature: Canvas Override - publish with a required field left empty
  As a site builder who adds a required field after content exists
  I want editors to still publish per-content layouts from the Canvas editor
  So that a field they cannot edit in Canvas never blocks the publish

  # Regression guard for https://www.drupal.org/project/canvas_override/issues/3621474
  # The job posting comes from tests/fixtures/job_posting_test_base without a
  # salary. Making "Salary range" required afterwards must not block a Canvas
  # publish, while the node edit form keeps asking for it.

  Background:
    Given I am a logged in user with the "Webmaster" user

  Scenario: A Canvas publish succeeds while a required field is empty
    # Start from the fixture title, so re-runs on a kept site make a change.
    Given I make the "field_salary_range" field of the "job_posting" content type optional
    And I go to the job posting test content
    And I click the "node edit tab" element
    And I fill in "title[0][value]" with "Senior Drupal Developer (Amman or remote)"
    And I press "Save"
    And I make the "field_salary_range" field of the "job_posting" content type required
    And I watch the Canvas publish API calls
    When I go to the job posting test content
    And I click the "node canvas override tab" element
    And I change the content title in the Canvas editor to "Senior Drupal Developer (Amman, Dubai or remote)"
    And I publish the Canvas page changes through the editor
    Then the Canvas publish API call should have succeeded
    When I go to the job posting test content
    Then I should see "Senior Drupal Developer (Amman, Dubai or remote)"

  Scenario: The node edit form still requires the field
    Given I make the "field_salary_range" field of the "job_posting" content type required
    When I go to the job posting test content
    And I click the "node edit tab" element
    And I press "Save"
    # The browser (required attribute) or Drupal refuses the save.
    Then the url should match "/node/\d+/edit"
    And I make the "field_salary_range" field of the "job_posting" content type optional
