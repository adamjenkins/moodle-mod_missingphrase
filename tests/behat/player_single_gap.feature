@mod @mod_missingphrase
Feature: Fill a single gap in the Missing Phrase player
  In order to recognise a word in context
  As a student
  I need to tap a word into the gap, change my mind, submit and see the correct sentence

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
      | activity | qid | sentence                         | tiles     | answer |
      | MP1      | 001 | Ka haere au ki te {g1} ānaianei. | hongi,toa | g1:toa |

  @javascript
  Scenario: Place a word, replace it with another, submit and reach the summary
    Given I am on the "MP1" "activity" page logged in as "student1"
    And I should see "Listening – Fill the missing words"
    When I press "Start"
    Then I should see "1 of 1"
    And I should see "1 gap left to fill."
    And the "Submit" "button" should be disabled
    And gap 1 in the missing phrase player should be empty
    When I choose the tile "hongi" in the missing phrase player
    Then gap 1 in the missing phrase player should contain "hongi"
    And the "Submit" "button" should be enabled
    And I should see "All gaps are filled."
    When I choose the tile "toa" in the missing phrase player
    Then gap 1 in the missing phrase player should contain "toa"
    And I should not see "Correct sentence:"
    And I should not see "Well done!"
    When I press "Submit"
    Then I should see "Well done!"
    And I should see "Correct sentence:"
    And I should see "Ka haere au ki te toa ānaianei." in the "[data-region='feedbackpanel']" "css_element"
    And gap 1 in the missing phrase player should be marked "correct"
    And I should not see "Reset answer"
    When I press "See your results"
    Then I should see "Session complete"
    And I should see "Questions completed: 1 of 1"
    And I should see "Correct" in the ".missingphrase-summary-list" "css_element"
    And I should see "Back to course"

  @javascript
  Scenario: A wrong word is marked in words and the model sentence is shown
    Given I am on the "MP1" "activity" page logged in as "student1"
    And I press "Start"
    When I choose the tile "hongi" in the missing phrase player
    And I press "Submit"
    Then I should see "Not quite. Listen to the correct sentence."
    And I should not see "Well done!"
    And I should see "not correct" in the "[data-region='feedbackpanel']" "css_element"
    And I should see "Ka haere au ki te hongi ānaianei." in the "[data-region='feedbackpanel']" "css_element"
    And I should see "Ka haere au ki te toa ānaianei." in the "[data-region='feedbackpanel']" "css_element"
    And gap 1 in the missing phrase player should be marked "incorrect"
    When I press "See your results"
    Then I should see "Not fully correct" in the ".missingphrase-summary-list" "css_element"
    And I should see "Practise difficult sentences"
