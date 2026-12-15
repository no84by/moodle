@core @core_auth @javascript
Feature: Sign in with a passkey
  In order to sign in without typing my password
  As a user
  I need to add a passkey to my account and use it on the login page

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | student1 | Sam       | Student  | student1@example.com |
    And the following config values are set as admin:
      | enablepasskeys | 1 |

  Scenario: Add a passkey, log out and sign in with it
    Given I add a virtual passkey authenticator
    And I log in as "student1"
    And I visit "/user/passkeys.php"
    And I should see "You have no passkeys yet."
    When I set the following fields to these values:
      | Passkey name | Test laptop |
      | Password     | student1    |
    And I press "Add a passkey"
    Then I should see "Test laptop" in the "passkeys" "table"
    And I log out
    And I visit "/login/index.php"
    And I press "Sign in with a passkey"
    Then I should see "Dashboard"
    And "Log out" "link" should exist in the "#user-action-menu" "css_element"

  Scenario: Add a passkey on a USB security key and sign in with it
    Given I add a virtual USB security key
    And I log in as "student1"
    And I visit "/user/passkeys.php"
    When I set the following fields to these values:
      | Passkey name | Security key |
      | Password     | student1     |
    And I press "Add a passkey"
    Then I should see "Security key" in the "passkeys" "table"
    And I log out
    And I visit "/login/index.php"
    And I press "Sign in with a passkey"
    Then I should see "Dashboard"
    And "Log out" "link" should exist in the "#user-action-menu" "css_element"

  Scenario: Adding a passkey asks for the current password
    Given I add a virtual passkey authenticator
    And I log in as "student1"
    And I visit "/user/passkeys.php"
    When I set the following fields to these values:
      | Passkey name | Test laptop |
      | Password     | wrong       |
    And I press "Add a passkey"
    Then I should see "You have no passkeys yet."

  Scenario: Remove a passkey
    Given I add a virtual passkey authenticator
    And I log in as "student1"
    And I visit "/user/passkeys.php"
    And I set the following fields to these values:
      | Passkey name | Test laptop |
      | Password     | student1    |
    And I press "Add a passkey"
    And I should see "Test laptop" in the "passkeys" "table"
    When I click on "Remove" "link" in the "Test laptop" "table_row"
    And I press "Continue"
    Then I should see "You have no passkeys yet."

  Scenario: Passkey sign-in is not offered when it is turned off
    Given the following config values are set as admin:
      | enablepasskeys | 0 |
    When I visit "/login/index.php"
    Then "Sign in with a passkey" "button" should not exist

  Scenario: Passkeys can be removed while passkey sign-in is turned off
    Given I add a virtual passkey authenticator
    And I log in as "student1"
    And I visit "/user/passkeys.php"
    And I set the following fields to these values:
      | Passkey name | Test laptop |
      | Password     | student1    |
    And I press "Add a passkey"
    And I should see "Test laptop" in the "passkeys" "table"
    And the following config values are set as admin:
      | enablepasskeys | 0 |
    When I visit "/user/passkeys.php"
    Then I should see "Test laptop" in the "passkeys" "table"
    And "Add a passkey" "button" should not exist
    And I click on "Remove" "link" in the "Test laptop" "table_row"
    And I press "Continue"
    And I should see "You have no passkeys yet."

  Scenario: Passkeys page shows the Preferences and Passkeys breadcrumb once
    Given I log in as "student1"
    When I visit "/user/passkeys.php"
    Then "(//ol[contains(concat(' ', normalize-space(@class), ' '), ' breadcrumb ')]/li[normalize-space(.)='Preferences'])[1]" "xpath_element" should exist
    And "(//ol[contains(concat(' ', normalize-space(@class), ' '), ' breadcrumb ')]/li[normalize-space(.)='Preferences'])[2]" "xpath_element" should not exist
    And "(//ol[contains(concat(' ', normalize-space(@class), ' '), ' breadcrumb ')]/li[normalize-space(.)='Passkeys'])[1]" "xpath_element" should exist
    And "(//ol[contains(concat(' ', normalize-space(@class), ' '), ' breadcrumb ')]/li[normalize-space(.)='Passkeys'])[2]" "xpath_element" should not exist
    And the following config values are set as admin:
      | enablepasskeys | 0 |
    And I visit "/user/passkeys.php"
    Then "(//ol[contains(concat(' ', normalize-space(@class), ' '), ' breadcrumb ')]/li[normalize-space(.)='Preferences'])[1]" "xpath_element" should exist
    And "(//ol[contains(concat(' ', normalize-space(@class), ' '), ' breadcrumb ')]/li[normalize-space(.)='Preferences'])[2]" "xpath_element" should not exist
    And "(//ol[contains(concat(' ', normalize-space(@class), ' '), ' breadcrumb ')]/li[normalize-space(.)='Passkeys'])[1]" "xpath_element" should exist
    And "(//ol[contains(concat(' ', normalize-space(@class), ' '), ' breadcrumb ')]/li[normalize-space(.)='Passkeys'])[2]" "xpath_element" should not exist
