@mod @mod_missingphrase
Feature: Use the Missing Phrase player with the keyboard only
  In order to take part without a mouse or touch screen
  As a student
  I need every control to be a button that works with the keyboard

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
      | activity      | name           | course | idnumber | shufflequestions | shuffletiles | autoadvance |
      | missingphrase | Week 3 phrases | C1     | MP1      | 0                | 0            | 0           |
    And the following "mod_missingphrase > questions" exist:
      | activity | qid | sentence                          | tiles        | answer                |
      | MP1      | 001 | Ka {g1} au {g2} te {g3} ānaianei. | toa,haere,ki | g1:haere,g2:ki,g3:toa |

  @javascript
  Scenario: Answer a question and reach the summary with the keyboard
    Given I am on the "MP1" "activity" page logged in as "student1"
    When I press the missing phrase "startsession" button with the keyboard
    Then I should see "1 of 1"
    When I choose the tile "haere" in the missing phrase player with the keyboard
    And I choose the tile "ki" in the missing phrase player with the keyboard
    And I choose the tile "toa" in the missing phrase player with the keyboard
    Then gap 1 in the missing phrase player should contain "haere"
    And gap 2 in the missing phrase player should contain "ki"
    And gap 3 in the missing phrase player should contain "toa"
    When I press the missing phrase "submit" button with the keyboard
    Then I should see "Well done!"
    When I press the missing phrase "next" button with the keyboard
    Then I should see "Session complete"

  @javascript @accessibility
  Scenario: The start screen, question, feedback and summary meet accessibility standards
    Given I am on the "MP1" "activity" page logged in as "student1"
    And the "region-main" "region" should meet accessibility standards
    When I press "Start"
    Then I should see "1 of 1"
    And the "region-main" "region" should meet accessibility standards
    When I choose the tile "haere" in the missing phrase player
    And I choose the tile "ki" in the missing phrase player
    And I choose the tile "toa" in the missing phrase player
    And I press "Submit"
    Then I should see "Well done!"
    And the "region-main" "region" should meet accessibility standards
    When I press "See your results"
    Then I should see "Session complete"
    And the "region-main" "region" should meet accessibility standards
