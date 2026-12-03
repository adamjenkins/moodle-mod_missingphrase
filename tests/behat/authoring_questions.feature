@mod @mod_missingphrase
Feature: Manage the questions of a Missing Phrase activity
  In order to build a listening activity
  As a teacher
  I need to add, edit, publish and delete questions

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Teacher   | One      | teacher1@example.com |
      | student1 | Student   | One      | student1@example.com |
    And the following "courses" exist:
      | fullname | shortname | format | summary |
      | Course 1 | C1        | topics |         |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
    And the following "activities" exist:
      | activity      | name         | course | idnumber |
      | missingphrase | Week 3 words | C1     | MP1      |

  @javascript @_file_upload
  Scenario: Add a question with its recordings and publish it
    Given I am on the "MP1" "activity" page logged in as "teacher1"
    And I navigate to "Questions" in current page administration
    And I should see "This activity has no questions yet."
    When I click on "Add question" "link"
    And I set the following fields to these values:
      | Sentence      | Ka haere au ki te {g1} ānaianei. |
      | Tile 1: text  | hongi                            |
      | Tile 2: text  | toa                              |
    And I press "Update gaps"
    And I upload "mod/missingphrase/tests/fixtures/tiny.mp3" file to "Incomplete-sentence recording" filemanager
    And I upload "mod/missingphrase/tests/fixtures/tiny.mp3" file to "Complete-sentence recording" filemanager
    And I upload "mod/missingphrase/tests/fixtures/tiny.mp3" file to "Tile 1: recording" filemanager
    And I upload "mod/missingphrase/tests/fixtures/tiny.mp3" file to "Tile 2: recording" filemanager
    And I set the field "Gap 1 (g1)" to "Tile 2: toa"
    And I press "Save changes"
    Then I should see "Question 001 saved. Model sentence: Ka haere au ki te toa ānaianei."
    And I should see "Published" in the "001" "table_row"
    And I should see "1 question(s), 1 offered to learners."

  Scenario: A question without recordings stays a draft until it is complete
    Given the following "mod_missingphrase > questions" exist:
      | activity | qid | sentence                         | tiles     | answer | status | noaudio |
      | MP1      | 001 | Ka haere au ki te {g1} ānaianei. | hongi,toa | g1:toa | 0      | full    |
    And I am on the "MP1" "activity" page logged in as "teacher1"
    And I navigate to "Questions" in current page administration
    And I should see "Draft" in the "001" "table_row"
    And I should see "The complete-sentence recording is missing." in the "001" "table_row"
    And "Publish" "button" should not exist in the "001" "table_row"

  Scenario: Editing a question that learners have answered warns about a new revision
    Given the following "mod_missingphrase > questions" exist:
      | activity | qid | sentence                         | tiles     | answer |
      | MP1      | 001 | Ka haere au ki te {g1} ānaianei. | hongi,toa | g1:toa |
    And the following "mod_missingphrase > sessions" exist:
      | activity | user     | answers     | finish |
      | MP1      | student1 | 001=g1:toa  | 1      |
    And I am on the "MP1" "activity" page logged in as "teacher1"
    And I navigate to "Questions" in current page administration
    And I should see "Has learner answers" in the "001" "table_row"
    When I click on "Edit" "link" in the "001" "table_row"
    Then I should see "Learners have already answered this question. Saving changes creates a new revision"
    And I set the field "Sentence" to "Ka hoki au ki te {g1} ānaianei."
    And I press "Save changes"
    And I should see "Question 001 saved. Model sentence: Ka hoki au ki te toa ānaianei."
    And I should see "revision 2" in the "001" "table_row"

  Scenario: Deleting a question that learners have answered archives it
    Given the following "mod_missingphrase > questions" exist:
      | activity | qid | sentence                         | tiles     | answer |
      | MP1      | 001 | Ka haere au ki te {g1} ānaianei. | hongi,toa | g1:toa |
      | MP1      | 002 | He {g1} tēnei.                   | kuri,toa  | g1:kuri |
    And the following "mod_missingphrase > sessions" exist:
      | activity | user     | answers                   | finish |
      | MP1      | student1 | 001=g1:toa;002=g1:kuri    | 1      |
    And I am on the "MP1" "activity" page logged in as "teacher1"
    And I navigate to "Questions" in current page administration
    When I click on "Delete" "link" in the "002" "table_row"
    Then I should see "Delete question 002"
    And I should see "Learners have answered this question. It will be hidden and archived"
    And I press "Delete"
    And I should see "Question 002 was archived"
    And "002" "table_row" should not exist
    And I should see "1 deleted question(s) are kept for reports because learners answered them."
