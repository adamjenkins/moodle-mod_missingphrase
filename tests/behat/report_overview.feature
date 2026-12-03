@mod @mod_missingphrase
Feature: Teachers read the Missing Phrase reports
  In order to see where learners struggle with words in context
  As a teacher
  I need an overview, a question drill-down with the gap table, and a learner list, which learners cannot open

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Teacher   | One      | teacher1@example.com |
      | student1 | Aroha     | Ngata    | student1@example.com |
      | student2 | Zoe       | Chen     | student2@example.com |
      | student3 | Mere      | Tipene   | student3@example.com |
    And the following "courses" exist:
      | fullname | shortname | format | summary |
      | Course 1 | C1        | topics |         |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
      | student3 | C1     | student        |
    And the following "activities" exist:
      | activity      | name      | course | idnumber |
      | missingphrase | Rerenga 1 | C1     | MP1      |
    And the following "mod_missingphrase > questions" exist:
      | activity | qid | sentence                         | tiles     | answer |
      | MP1      | 001 | Ka haere au ki te {g1} ānaianei. | hongi,toa | g1:toa |
    And the following "mod_missingphrase > sessions" exist:
      | activity | user     | answers      | finish |
      | MP1      | student1 | 001=g1:toa   | 1      |
      | MP1      | student2 | 001=g1:hongi | 1      |

  Scenario: The overview counts learners and answers, and a question shows its gap table
    Given I am on the "MP1" "missingphrase activity" page logged in as "teacher1"
    When I navigate to "Reports" in current page administration
    Then I should see "Eligible learners"
    And I should see "2 of 3"
    And I should see "1 of 2"
    When I click on "Questions" "link" in the "region-main" "region"
    And I click on "001" "link" in the "region-main" "region"
    Then I should see "Question 001, revision 1"
    And I should see "Ka haere au ki te toa ānaianei."
    And I should see "canonical reference" in the "toa" "table_row"
    And I should see "Incorrect" in the "hongi" "table_row"
    And I should not see "canonical reference" in the "hongi" "table_row"
    And I should see "Ka haere au ki te hongi ānaianei."

  Scenario: The learner list includes learners who have not attempted the activity
    Given I am on the "MP1" "missingphrase activity" page logged in as "teacher1"
    When I navigate to "Reports" in current page administration
    And I click on "Learners" "link" in the "region-main" "region"
    Then I should see "Not attempted" in the "Mere Tipene" "table_row"
    And I should not see "Not attempted" in the "Aroha Ngata" "table_row"
    When I click on "Zoe Chen" "link" in the "region-main" "region"
    Then I should see "Ka haere au ki te hongi ānaianei."
    And I should see "Delete this session"

  Scenario: A learner cannot open the reports
    Given I am on the "MP1" "missingphrase activity" page logged in as "student1"
    Then "Reports" "link" should not exist in current page administration
    And I should not see "Eligible learners"
