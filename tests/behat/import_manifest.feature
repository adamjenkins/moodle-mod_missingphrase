@mod @mod_missingphrase
Feature: Import Missing Phrase questions from a package
  In order to add many recorded questions at once
  As a teacher
  I need to upload a package, check every question and confirm the import

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Teacher   | One      | teacher1@example.com |
    And the following "courses" exist:
      | fullname | shortname | format | summary |
      | Course 1 | C1        | topics |         |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
    And the following "activities" exist:
      | activity      | name         | course | idnumber |
      | missingphrase | Week 3 words | C1     | MP1      |

  @javascript @_file_upload
  Scenario: Review a manifest package and confirm the import
    Given I am on the "MP1" "activity" page logged in as "teacher1"
    And I navigate to "Import questions" in current page administration
    When I upload "mod/missingphrase/tests/fixtures/import_manifest.zip" file to "Files" filemanager
    And I press "Upload and check"
    Then I should see "Check the questions before importing"
    And I should see "New: 2. Updated: 0. Conflicts: 0."
    And I should see "Question 001"
    And I should see "Question 002"
    And I should see "Ka haere au ki te toa ānaianei."
    And I press "Import 2 question(s)"
    And I should see "Import finished: 2 question(s) created, 0 updated, 0 removed or archived."
    And I should see "Published" in the "001" "table_row"
    And I should see "Published" in the "002" "table_row"

  @javascript @_file_upload
  Scenario: Cancelling the review imports nothing
    Given I am on the "MP1" "activity" page logged in as "teacher1"
    And I navigate to "Import questions" in current page administration
    When I upload "mod/missingphrase/tests/fixtures/import_manifest.zip" file to "Files" filemanager
    And I press "Upload and check"
    And I press "Cancel"
    And I navigate to "Questions" in current page administration
    Then I should see "This activity has no questions yet."

  @javascript @_file_upload
  Scenario: A package with a path outside the archive is refused
    Given I am on the "MP1" "activity" page logged in as "teacher1"
    And I navigate to "Import questions" in current page administration
    When I upload "mod/missingphrase/tests/fixtures/import_malicious.zip" file to "Files" filemanager
    And I press "Upload and check"
    Then I should see "The package cannot be imported:"
    And I should see "points outside the archive"
    And "confirmimport" "button" should not exist
    And I navigate to "Questions" in current page administration
    And I should see "This activity has no questions yet."
