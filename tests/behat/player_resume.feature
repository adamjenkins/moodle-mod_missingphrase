@mod @mod_missingphrase
Feature: Resume a Missing Phrase session and look back at earlier questions
  In order to continue where I stopped
  As a student
  I need my unsubmitted answer kept on the server and earlier questions shown read-only

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | student1 | Student   | One      | student1@example.com |
    And the following "courses" exist:
      | fullname | shortname | format | summary |
      | Course 1 | C1        | topics |         |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | student1 | C1     | student |
    And the following "activities" exist:
      | activity      | name         | course | idnumber | shufflequestions | shuffletiles | autoadvance |
      | missingphrase | Week 3 words | C1     | MP1      | 0                | 0            | 0           |
    And the following "mod_missingphrase > questions" exist:
      | activity | qid | sentence                         | tiles           | answer          |
      | MP1      | 001 | Ka haere au ki te {g1} ānaianei. | hongi,toa       | g1:toa          |
      | MP1      | 002 | Kei te {g1} {g2}.                | pai,ahau,ngenge | g1:pai,g2:ahau  |

  @javascript
  Scenario: A draft survives a reload
    Given I am on the "MP1" "activity" page logged in as "student1"
    And I press "Start"
    And I choose the tile "hongi" in the missing phrase player
    When I reload the page
    Then I should see "You have a session in progress: 0 of 2 questions answered."
    And I should not see "Practise difficult sentences"
    When I press "Resume"
    Then gap 1 in the missing phrase player should contain "hongi"
    And I should see "1 of 2"

  @javascript
  Scenario: Previous shows a submitted question read-only
    Given I am on the "MP1" "activity" page logged in as "student1"
    And I press "Start"
    And I choose the tile "toa" in the missing phrase player
    And I press "Submit"
    And I should see "Well done!"
    When I press "Next"
    Then I should see "2 of 2"
    And I should not see "Well done!"
    And I choose the tile "pai" in the missing phrase player
    When I press "Previous"
    Then I should see "1 of 2"
    And I should see "Well done!"
    And gap 1 in the missing phrase player should contain "toa"
    And I should not see "Reset answer"
    And the "Next" "button" should be enabled
    When I press "Next"
    Then I should see "2 of 2"
    And gap 1 in the missing phrase player should contain "pai"
    And I should see "Reset answer"
