@mod @mod_missingphrase
Feature: Fill several gaps in the Missing Phrase player
  In order to rebuild a sentence in the right order
  As a student
  I need to fill gaps in order, retarget, swap, clear, undo and reset before I submit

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
  Scenario: Fill in order, retarget and swap, clear, undo and reset
    Given I am on the "MP1" "activity" page logged in as "student1"
    And I press "Start"
    And I should see "3 gaps left to fill."
    When I choose the tile "toa" in the missing phrase player
    And I choose the tile "haere" in the missing phrase player
    Then gap 1 in the missing phrase player should contain "toa"
    And gap 2 in the missing phrase player should contain "haere"
    And gap 3 in the missing phrase player should be empty
    And the "Submit" "button" should be disabled
    When I choose the tile "ki" in the missing phrase player
    Then gap 3 in the missing phrase player should contain "ki"
    And the "Submit" "button" should be enabled
    # Retarget a filled gap: haere is in gap 2, so choosing it for gap 1 swaps the two.
    When I select gap 1 in the missing phrase player
    And I choose the tile "haere" in the missing phrase player
    Then gap 1 in the missing phrase player should contain "haere"
    And gap 2 in the missing phrase player should contain "toa"
    And gap 3 in the missing phrase player should contain "ki"
    # Clear a gap, then move a tile into it (its old gap becomes empty).
    When I clear gap 2 in the missing phrase player
    Then gap 2 in the missing phrase player should be empty
    And I should see "1 gap left to fill."
    And the "Submit" "button" should be disabled
    When I choose the tile "ki" in the missing phrase player
    Then gap 2 in the missing phrase player should contain "ki"
    And gap 3 in the missing phrase player should be empty
    # Undo twice: back before the move, then before the clear.
    When I press "Undo"
    Then gap 2 in the missing phrase player should be empty
    And gap 3 in the missing phrase player should contain "ki"
    When I press "Undo"
    Then gap 2 in the missing phrase player should contain "toa"
    # Reset clears everything.
    When I press "Reset answer"
    Then gap 1 in the missing phrase player should be empty
    And gap 2 in the missing phrase player should be empty
    And gap 3 in the missing phrase player should be empty
    And the "Submit" "button" should be disabled
    And I should see "3 gaps left to fill."

  @javascript
  Scenario: The right words in the wrong order are not correct
    Given I am on the "MP1" "activity" page logged in as "student1"
    And I press "Start"
    When I choose the tile "toa" in the missing phrase player
    And I choose the tile "haere" in the missing phrase player
    And I choose the tile "ki" in the missing phrase player
    And I press "Submit"
    Then I should see "Not quite. Listen to the correct sentence."
    And I should not see "Well done!"
    And I should see "Ka toa au haere te ki ānaianei." in the "[data-region='feedbackpanel']" "css_element"
    And I should see "Ka haere au ki te toa ānaianei." in the "[data-region='feedbackpanel']" "css_element"
    And gap 1 in the missing phrase player should be marked "incorrect"
    And gap 3 in the missing phrase player should be marked "incorrect"

  @javascript
  Scenario: The right words in the right order are correct
    Given I am on the "MP1" "activity" page logged in as "student1"
    And I press "Start"
    When I choose the tile "haere" in the missing phrase player
    And I choose the tile "ki" in the missing phrase player
    And I choose the tile "toa" in the missing phrase player
    And I press "Submit"
    Then I should see "Well done!"
    And I should not see "Not quite"
    And gap 2 in the missing phrase player should be marked "correct"
