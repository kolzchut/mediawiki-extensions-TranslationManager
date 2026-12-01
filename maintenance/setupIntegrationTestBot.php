<?php
/**
 * Provision a bot user + bot password for the RemoteWikiApi integration test suite.
 *
 * Usage:
 *   php maintenance/run.php \
 *     extensions/WikiRights/TranslationManager/maintenance/setupIntegrationTestBot.php \
 *     --wiki=<targetWikiId> [--user=<name>] [--app=<appId>] [--force-new-password]
 *
 * What it does:
 *   1. Creates the user through core (`User::createNew`) unless it already exists. The name is
 *      canonicalised first, so `TMIntBot_kz_ar` is stored and looked up as `TMIntBot kz ar`.
 *      Every read goes to the primary, and core resolves the `user` and `actor` tables through
 *      `$wgSharedTables`, so on the kz dev farm the user lands in the shared tables on kz_he.
 *   2. Adds the user to the `editor`, `sysop` and `bot` groups (idempotent).
 *   3. Creates a bot password for app id `TMIntegration` with grants
 *      `basic, highvolume, editpage, createeditmovepage`. If one already exists and
 *      --force-new-password is given, the secret is rotated.
 *   4. Prints the env vars the integration test needs, the target language included.
 *
 * A rerun reuses the user, adds only missing groups and leaves an existing bot password alone,
 * unless --force-new-password asks for a new secret.
 *
 * Not for production. This is a dev-only test fixture, so it refuses to run unless the
 * MW_ENVIRONMENT environment variable is exactly `development`. The dev containers set it
 * explicitly; staging and production set `staging` and `production`. An unset variable is
 * refused too, because it does not show that this is a dev environment.
 *
 * The check runs before MediaWiki is loaded, so a refused run reads no settings and opens
 * no database connection.
 */

// @codeCoverageIgnoreStart
if ( getenv( 'MW_ENVIRONMENT' ) !== 'development' ) {
	$tmEnvironment = getenv( 'MW_ENVIRONMENT' );
	fwrite( STDERR,
		"Refusing to run: this script provisions an integration-test fixture and runs only " .
		"when MW_ENVIRONMENT is 'development'. MW_ENVIRONMENT is " .
		( $tmEnvironment === false ? 'not set' : "'$tmEnvironment'" ) . ".\n"
	);
	exit( 1 );
}

$IP = getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 4 );
require_once "$IP/maintenance/Maintenance.php";
// @codeCoverageIgnoreEnd

use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\User\BotPassword;
use MediaWiki\User\CentralId\CentralIdLookup;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDBAccessObject;

// phpcs:ignore MediaWiki.Files.ClassMatchesFilename.NotMatch -- renaming the class or script is out of scope
class SetupTranslationManagerIntegrationTestBot extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription(
			'Provision a bot user + bot password on the target wiki for the RemoteWikiApi ' .
			'integration test suite. Dev-only.'
		);
		$this->addOption( 'user', 'Username to create/use', false, true );
		$this->addOption( 'app', 'Bot-password app id', false, true );
		$this->addOption(
			'force-new-password',
			'Rotate the bot password if one already exists',
			false, false
		);
	}

	public function execute() {
		$userName = $this->getOption( 'user', 'TMIntBot_' . $GLOBALS['wgDBname'] );
		$appId    = $this->getOption( 'app', 'TMIntegration' );

		$services = MediaWikiServices::getInstance();
		$userFactory = $services->getUserFactory();
		$groupManager = $services->getUserGroupManager();
		$wikiId = $services->getConnectionProvider()->getPrimaryDatabase()->getDomainID();

		// 1. Ensure the user exists. The name the option gives is not necessarily canonical
		// (the default carries underscores), and core stores and looks up only the canonical
		// form, so canonicalise it before anything reads or writes the user table.
		$nameUser = $userFactory->newFromName( $userName );
		if ( !$nameUser ) {
			$this->fatalError( "Invalid username: $userName" );
		}
		$userName = $nameUser->getName();

		$user = $this->loadUserFromPrimary( $userName );
		if ( $user ) {
			$this->output( "Reusing existing user $userName (id={$user->getId()})\n" );
		} else {
			$this->output( "Creating user $userName for $wikiId\n" );
			// Null when another process inserted the name first; the reload below finds it.
			User::createNew( $userName );
			$user = $this->loadUserFromPrimary( $userName );
			if ( !$user ) {
				$this->fatalError( "User creation failed for $userName" );
			}
			$this->output( "  created with id={$user->getId()}\n" );
		}

		// 2. Ensure groups.
		$groups = $groupManager->getUserGroups( $user, IDBAccessObject::READ_LATEST );
		foreach ( [ 'editor', 'sysop', 'bot' ] as $group ) {
			if ( in_array( $group, $groups, true ) ) {
				continue;
			}
			if ( !$groupManager->addUserToGroup( $user, $group ) ) {
				$this->fatalError( "Could not add $userName to group $group" );
			}
			$this->output( "  added to group: $group\n" );
		}

		// 3. Create or rotate the bot password.
		$centralId = $services->getCentralIdLookupFactory()->getLookup()->centralIdFromLocalUser(
			$user, CentralIdLookup::AUDIENCE_RAW, IDBAccessObject::READ_LATEST
		);
		if ( $centralId === 0 ) {
			$this->fatalError( "Could not resolve a central ID for $userName" );
		}

		$existing = BotPassword::newFromUser( $user, $appId, IDBAccessObject::READ_LATEST );
		$shouldRotate = $existing === null || $this->hasOption( 'force-new-password' );
		if ( !$shouldRotate ) {
			$this->output(
				"\nBot password already exists for $userName@$appId. " .
				"Re-run with --force-new-password to rotate the secret.\n"
			);
			return;
		}

		$bp = BotPassword::newUnsaved( [
			'centralId'    => $centralId,
			'appId'        => $appId,
			'restrictions' => MWRestrictions::newDefault(),
			'grants'       => [ 'basic', 'highvolume', 'editpage', 'createeditmovepage' ],
		] );
		$secret = BotPassword::generatePassword( $services->getMainConfig() );
		$passObj = $services->getPasswordFactory()->newFromPlaintext( $secret );
		$status = $bp->save( $existing ? 'update' : 'insert', $passObj );
		if ( !$status->isOK() ) {
			$this->fatalError(
				'Bot password save failed: ' . $status->getWikiText( false, false, 'en' )
			);
		}

		// The language code fills $1 in the API URL; on the kz farm it is also the --wiki id.
		$targetLang = $services->getContentLanguage()->getCode();
		$this->output(
			"\n=== Integration test env vars ===\n" .
			"TRANSLATIONMANAGER_TEST_USER='{$userName}@{$appId}'\n" .
			"TRANSLATIONMANAGER_TEST_PASSWORD='{$secret}'\n" .
			"TRANSLATIONMANAGER_TEST_TARGET_WIKI='{$wikiId}'\n" .
			"TRANSLATIONMANAGER_TEST_TARGET_LANG='{$targetLang}'\n" .
			"# Also set TRANSLATIONMANAGER_TEST_API_URL; on the kz dev stack:\n" .
			"#   TRANSLATIONMANAGER_TEST_API_URL='http://kz-main-nginx/w/\$1/api.php'\n"
		);
	}

	/**
	 * Look the user up by canonical name on the primary, bypassing the replica and the
	 * in-process user caches, so a row inserted moments ago is found.
	 *
	 * @param string $userName Canonical user name
	 * @return User|null The user, or null if no registered user has that name
	 */
	private function loadUserFromPrimary( string $userName ): ?User {
		$services = MediaWikiServices::getInstance();
		$identity = $services->getUserIdentityLookup()
			->getUserIdentityByName( $userName, IDBAccessObject::READ_LATEST );
		if ( !$identity || !$identity->isRegistered() ) {
			return null;
		}
		$user = $services->getUserFactory()->newFromUserIdentity( $identity );
		$user->load( IDBAccessObject::READ_LATEST );
		return $user;
	}
}

// @codeCoverageIgnoreStart
$maintClass = SetupTranslationManagerIntegrationTestBot::class;
require_once RUN_MAINTENANCE_IF_MAIN;
// @codeCoverageIgnoreEnd
