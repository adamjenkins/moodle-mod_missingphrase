@mod @mod_missingphrase @core_completion
Feature: Complete a Missing Phrase activity by submitting every question
  In order to show that I took part
  As a student
  I need the activity to be marked complete once every question of one full session is submitted

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | student1 | Student   | One      | student1@example.com |
    And the following "courses" exist:
      | fullname | shortname | format | enablecompletion | summary |
      | Course 1 | C1        | topics | 1                |         |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | student1 | C1     | student |
    And the following "activities" exist:
      | activity      | name         | course | idnumber | shufflequestions | shuffletiles | autoadvance | completion | completionsubmitall |
      | missingphrase | Week 3 words | C1     | MP1      | 0                | 0            | 0           | 2          | 1                   |
    And the following "mod_missingphrase > questions" exist:
      | activity | qid | sentence                         | tiles       | answer   |
      | MP1      | 001 | Ka haere au ki te {g1} ānaianei. | hongi,toa   | g1:toa   |
      | MP1      | 002 | Kei te {g1} ahau.                | pai,ngenge  | g1:pai   |

  @javascript
  Scenario: The activity is complete only after the last question is submitted, right or wrong
    Given I am on the "MP1" "activity" page logged in as "student1"
    Then the "Submit every question in one session" completion condition of "Week 3 words" is displayed as "todo"
    When I press "Start"
    And I choose the tile "toa" in the missing phrase player
    And I press "Submit"
    Then I should see "Well done!"
    And I am on the "MP1" "activity" page
    And the "Submit every question in one session" completion condition of "Week 3 words" is displayed as "todo"
    When I press "Resume"
    And I choose the tile "ngenge" in the missing phrase player
    And I press "Submit"
    Then I should see "Not quite. Listen to the correct sentence."
    And I am on the "MP1" "activity" page
    And the "Submit every question in one session" completion condition of "Week 3 words" is displayed as "done"
