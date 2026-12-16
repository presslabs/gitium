<?php
/**
 * Gitium provides automatic git version control and deployment for
 * your plugins and themes integrated into wp-admin.
 *
 * Copyright (C) 2014-2025 PRESSINFRA SRL <ping@presslabs.com>
 *
 * Gitium is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * any later version.
 *
 * Gitium is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Gitium. If not, see <http://www.gnu.org/licenses/>.
 *
 * @package         Gitium
 */

// The webhooks load WordPress with SHORTINIT, which stops before l10n.php: load it like core does on
// its early error paths, so that the messages of Gitium don't die with "Call to undefined function
// __()". Not a __() of our own: core loads l10n.php itself on some error paths (e.g.
// wpdb::print_error()), which would then die with "Cannot redeclare __()" instead of the DB error.
if ( ! function_exists( '__' ) && function_exists( 'wp_load_translations_early' ) ) {
	wp_load_translations_early();
}

function gitium_error_log( $message ) {
	if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) { return; }
	error_log( "gitium_error_log: $message" );
}

function wp_content_is_versioned() {
	return file_exists( WP_CONTENT_DIR . '/.git' );
}

if ( ! function_exists( 'gitium_enable_maintenance_mode' ) ) :
	function gitium_enable_maintenance_mode() {
		global $gitium_maintenance_lock;
		$file = ABSPATH . '/.maintenance';

		// The maintenance mode lasts only while a Gitium request holds a (shared) lock. If the PHP process
		// is killed (e.g. by a PHP-FPM timeout) the system releases the lock and the site is available
		// again, instead of being unavailable for 10 minutes.
		$lock_file = dirname( WP_CONTENT_DIR ) . '/.git/gitium-maintenance.lock';
		$gitium_maintenance_lock = @fopen( $lock_file, 'c' );
		if ( $gitium_maintenance_lock && flock( $gitium_maintenance_lock, LOCK_SH ) ) {
			$content = '<?php
// Written by Gitium, the maintenance mode ends when no Gitium request that started it is running.
$upgrading = ' . time() . ';
$gitium_lock = @fopen( ' . var_export( $lock_file, true ) . ', \'r\' );
if ( ! $gitium_lock || flock( $gitium_lock, LOCK_EX | LOCK_NB ) ) {
	$upgrading = 0;
}
if ( $gitium_lock ) {
	fclose( $gitium_lock );
}
';
		} else {
			$content = '<?php $upgrading = ' . time() . ';';
		}

		if ( false === file_put_contents( $file, $content ) ) {
			return false;
		} else {
			return true;
		}
	}
endif;

if ( ! function_exists( 'gitium_disable_maintenance_mode' ) ) :
	function gitium_disable_maintenance_mode() {
		global $gitium_maintenance_lock;
		$removed = unlink( ABSPATH . '/.maintenance' );
		if ( $gitium_maintenance_lock ) {
			flock( $gitium_maintenance_lock, LOCK_UN );
			fclose( $gitium_maintenance_lock );
			$gitium_maintenance_lock = null;
		}
		return $removed;
	}
endif;

function gitium_get_versions() {
	$versions = get_transient( 'gitium_versions' );
	if ( empty( $versions ) ) {
		$versions = gitium_update_versions();
	}
	return $versions;
}

function _gitium_commit_changes( $message, $dir = '.' ) {
	global $git;

	list( , $git_private_key ) = gitium_get_keypair();
	if (!$git_private_key)
		return false;
	$git->set_key( $git_private_key );

	$git->add( $dir );
	gitium_update_versions();
	$current_user = wp_get_current_user();
	return $git->commit( $message, $current_user->display_name, $current_user->user_email );
}

function _gitium_format_message( $name, $version = false, $prefix = '' ) {
	$commit_message = "`$name`";
	if ( $version ) {
		$commit_message .= " version $version";
	}
	if ( $prefix ) {
		$commit_message = "$prefix $commit_message";
	}
	return $commit_message;
}

/**
 * This function return the basic info about a path.
 *
 * base_path - means the path after wp-content dir (themes/plugins)
 * type      - can be file/theme/plugin
 * name      - the file name of the path, if it is a file, or the theme/plugin name
 * version   - the theme/plugin version, othewise null
 */
/* Some examples:

  with 'wp-content/themes/twentyten/style.css' will return:
  array(
    'base_path' => 'wp-content/themes/twentyten'
    'type'      => 'theme'
    'name'      => 'TwentyTen'
    'version'   => '1.12'
  )

  with 'wp-content/themes/twentyten/img/foo.png' will return:
  array(
    'base_path' => 'wp-content/themes/twentyten'
    'type'      => 'theme'
    'name'      => 'TwentyTen'
    'version'   => '1.12'
  )

  with 'wp-content/plugins/foo.php' will return:
  array(
    'base_path' => 'wp-content/plugins/foo.php'
    'type'      => 'plugin'
    'name'      => 'Foo'
    'varsion'   => '2.0'
  )

  with 'wp-content/plugins/autover/autover.php' will return:
  array(
    'base_path' => 'wp-content/plugins/autover'
    'type'      => 'plugin'
    'name'      => 'autover'
    'version'   => '3.12'
  )

  with 'wp-content/plugins/autover/' will return:
  array(
    'base_path' => 'wp-content/plugins/autover'
    'type'      => 'plugin'
    'name'      => 'autover'
    'version'   => '3.12'
  )
*/
function _gitium_module_by_path( $path ) {
	$versions = gitium_get_versions();

	// default values
	$module   = array(
		'base_path' => $path,
		'type'      => 'file',
		'name'      => basename( $path ),
		'version'   => null,
	);

	// find the base_path
	$split_path = explode( '/', $path );
	if ( 2 < count( $split_path ) ) {
		$module['base_path'] = "{$split_path[0]}/{$split_path[1]}/{$split_path[2]}";
	}

	// find other data for theme
	if ( array_key_exists( 'themes', $versions ) && 0 === strpos( $path, 'wp-content/themes/' ) ) {
		$module['type'] = 'theme';
		foreach ( $versions['themes'] as $theme => $data ) {
			if ( 0 === strpos( $path, "wp-content/themes/$theme" ) ) {
				$module['name']    = $data['name'];
				$module['version'] = $data['version'];
				break;
			}
		}
	}

	// find other data for plugin
	if ( array_key_exists( 'plugins', $versions ) && 0 === strpos( $path, 'wp-content/plugins/' ) ) {
		$module['type'] = 'plugin';
		foreach ( $versions['plugins'] as $plugin => $data ) {
			if ( '.' === dirname( $plugin ) ) { // single file plugin
				if ( "wp-content/plugins/$plugin" === $path ) {
					$module['base_path'] = $path;
					$module['name']      = $data['name'];
					$module['version']   = $data['version'];
					break;
				}
			} else if ( 'wp-content/plugins/' . dirname( $plugin ) === $module['base_path'] ) {
				$module['name']    = $data['name'];
				$module['version'] = $data['version'];
				break;
			}
		}
	}

	return $module;
}

function gitium_group_commit_modified_plugins_and_themes( $msg_append = '' ) {
	global $git;

	$uncommited_changes = $git->get_local_changes();
	$commit_groups = array();
	$commits = array();

	if ( ! empty( $msg_append ) ) {
		$msg_append = "($msg_append)";
	}
	foreach ( $uncommited_changes as $path => $action ) {
		$change = _gitium_module_by_path( $path );
		$change['action'] = $action;
		$commit_groups[ $change['base_path'] ] = $change;
	}

	foreach ( $commit_groups as $base_path => $change ) {
		$commit_message = _gitium_format_message( $change['name'], $change['version'], "{$change['action']} {$change['type']}" );
		$commit = _gitium_commit_changes( "$commit_message $msg_append", $base_path, false );
		if ( $commit ) {
			$commits[] = $commit;
		}
	}

	return $commits;
}

function gitium_commit_and_push_gitignore_file( $path = '' ) {
	global $git;

	$current_user = wp_get_current_user();
	if ( ! empty( $path ) ) { $git->rm_cached( $path ); }
	$git->add( '.gitignore' );
	$commit = $git->commit( 'Update the `.gitignore` file', $current_user->display_name, $current_user->user_email );
	gitium_merge_and_push( $commit );
}

/*
 * Escapes a file path as a .gitignore line that matches only that file: the pattern characters
 * (`\`, `*`, `?`, `[`), a leading `!` or `#` and the trailing spaces are escaped with a backslash.
 */
function gitium_gitignore_escape( $path ) {
	$line = addcslashes( $path, '\\*?[' );
	if ( '' !== $line && ( '!' === $line[0] || '#' === $line[0] ) ) {
		$line = '\\' . $line;
	}
	$trimmed = rtrim( $line, ' ' );
	return $trimmed . str_repeat( '\\ ', strlen( $line ) - strlen( $trimmed ) );
}

// Adds the file to .gitignore, removes it from version control and pushes the change
function gitium_ignore_path( $path ) {
	global $git;

	$line = gitium_gitignore_escape( $path );
	if ( ! $git->set_gitignore( join( "\n", array_unique( array_merge( explode( "\n", $git->get_gitignore() ), array( $line ) ) ) ) ) ) {
		return false;
	}
	gitium_commit_and_push_gitignore_file( $path );
	return true;
}

// Every request must use the same lock file, or a merge can run beside another one, and the cherry-pick
// of a running merge can be taken for the one of a killed merge. The webhook loads WordPress with
// SHORTINIT, without the plugins: a 'gitium_lock_path' filter doesn't apply there. To change the path,
// define GITIUM_LOCK_PATH in wp-config.php, which every request loads.
function gitium_merge_lock_path() {
	$path = defined( 'GITIUM_LOCK_PATH' ) ? GITIUM_LOCK_PATH : sys_get_temp_dir() . '/.gitium-lock';
	return apply_filters( 'gitium_lock_path', $path );
}

if ( ! function_exists( 'gitium_acquire_merge_lock' ) ) :
	// $timeout: seconds to wait for the lock, by default the request's max_execution_time - 5 (at least 10)
	function gitium_acquire_merge_lock( $timeout = null ) {
		$gitium_lock_path   = gitium_merge_lock_path();
		$gitium_lock_handle = @fopen( $gitium_lock_path, 'w+' );
		if ( ! $gitium_lock_handle ) {
			return false;
		}

		$lock_timeout    = ( null !== $timeout ) ? (int) $timeout
			: ( intval( ini_get( 'max_execution_time' ) ) > 10 ? intval( ini_get( 'max_execution_time' ) ) - 5 : 10 );
		$lock_timeout_ms = 10;
		$lock_retries    = 0;
		while ( ! flock( $gitium_lock_handle, LOCK_EX | LOCK_NB ) ) {
			usleep( $lock_timeout_ms * 1000 );
			$lock_retries++;
			if ( $lock_retries * $lock_timeout_ms > $lock_timeout * 1000 ) {
				return false; // timeout
			}
		}
		gitium_error_log( __FUNCTION__ );
		return array( $gitium_lock_path, $gitium_lock_handle );
	}
endif;

if ( ! function_exists( 'gitium_release_merge_lock' ) ) :
	function gitium_release_merge_lock( $lock ) {
		list( $gitium_lock_path, $gitium_lock_handle ) = $lock;
		gitium_error_log( __FUNCTION__ );
		flock( $gitium_lock_handle, LOCK_UN );
		fclose( $gitium_lock_handle );
	}
endif;

/*
 * Merges the commits with remote and pushes them back. $commits is the list of commits to merge, or a
 * Closure that makes them and returns that list: it's called under the merge lock, so that no git
 * command of another request (e.g. the auto-push of the next plugin of a bulk delete) runs while the
 * local changes are committed, and a commit can't be made during the merge.
 */
function gitium_merge_and_push( $commits ) {
	global $git;

	// a short wait, so that the merge and the push have time to finish before the web request is
	// killed; never merge without the lock, the merge is retried from WP-Cron instead
	$lock = gitium_acquire_merge_lock( 10 );
	if ( ! $lock ) {
		$lock_path = gitium_merge_lock_path();
		if ( ! @is_writable( $lock_path ) && ! @is_writable( dirname( $lock_path ) ) ) {
			// e.g. open_basedir: retrying would never help
			$git->set_last_error( "Could not open the Gitium lock file '$lock_path'" );
			return false;
		}
		$git->set_last_error( 'Another Gitium merge is in progress, this one will be retried in a minute' );
		gitium_schedule_merge_retry();
		return false;
	}

	// no other merge is running: a cherry-pick in progress was left by a merge that was killed
	if ( null === $git->recover_killed_merge() ) {
		gitium_release_merge_lock( $lock );
		gitium_retry_if_git_lock_held();
		return false;
	}

	if ( $commits instanceof Closure ) {
		$commits = (array) $commits();
	}

	if ( ! $git->fetch_ref() ) {
		gitium_release_merge_lock( $lock );
		gitium_retry_if_git_lock_held();
		return false;
	}

	$merge_status = $git->merge_with_accept_mine( $commits );

	// don't push a branch that wasn't merged: it would be rejected and hide the merge error.
	// Push before releasing the lock: a merge waiting for it would otherwise fetch while this push
	// is still on its way, rebuild these commits on the old remote branch and get its push rejected
	// (or get this one rejected), leaving the local branch diverged from the remote.
	$pushed = $merge_status && $git->push();

	gitium_release_merge_lock( $lock );

	if ( $pushed ) {
		delete_option( 'gitium_push_pending' );
		delete_transient( 'gitium_push_pending_check' );
	} else {
		gitium_retry_if_git_lock_held();
	}
	return $pushed;
}

/*
 * A git command of another process held one of the locks of git, e.g. `.git/index.lock` of a commit made
 * by WP-CLI outside the merge lock: the merge stopped cleanly, but nothing would merge again until the
 * next deploy or update. Retry it from WP-Cron. A lock left by a killed git is removed after 10 minutes
 * (see Git_Wrapper::remove_stale_locks()), so the retries end.
 */
function gitium_retry_if_git_lock_held() {
	global $git;

	$error = (string) $git->get_last_error();
	if ( false === strpos( $error, ".lock': File exists" ) ) {
		return;
	}
	error_log( 'gitium: the merge stopped on a git lock held by another process, it will be retried: ' . $error );
	gitium_schedule_merge_retry();
}

/*
 * WordPress puts the site in maintenance mode (the .maintenance file) while it updates plugins and themes.
 * When the update request is killed (e.g. by the PHP-FPM request_terminate_timeout) the file is left behind
 * and the site is unavailable for 10 minutes. While an update runs, the request holds a shared lock and the
 * .maintenance file is rewritten to keep the maintenance mode only while a request holds that lock: the
 * system releases the lock when the process dies, so the site is available again right away.
 */
define( 'GITIUM_MAINTENANCE_MARK', 'Written by Gitium' );

function gitium_maintenance_lock_path() {
	return GIT_DIR . '/.git/gitium-maintenance.lock';
}

// Holds the shared lock until this request ends
function gitium_hold_maintenance_lock() {
	global $gitium_maintenance_lock;
	if ( $gitium_maintenance_lock ) {
		return true;
	}
	if ( ! is_dir( GIT_DIR . '/.git' ) ) {
		return false;
	}
	$handle = @fopen( gitium_maintenance_lock_path(), 'c' );
	if ( ! $handle ) {
		return false;
	}
	if ( ! flock( $handle, LOCK_SH ) ) {
		fclose( $handle );
		return false;
	}
	$gitium_maintenance_lock = $handle;
	return true;
}

// Whether a request (an update) holding the lock is still running
function gitium_maintenance_lock_is_held() {
	$handle = @fopen( gitium_maintenance_lock_path(), 'r' );
	if ( ! $handle ) {
		return false;
	}
	$free = flock( $handle, LOCK_EX | LOCK_NB );
	fclose( $handle );
	return ! $free;
}

function gitium_maintenance_file_content( $upgrading ) {
	return '<?php
// ' . GITIUM_MAINTENANCE_MARK . ', the maintenance mode ends when no Gitium request that started it is running.
$upgrading = ' . (int) $upgrading . ';
$gitium_lock = @fopen( ' . var_export( gitium_maintenance_lock_path(), true ) . ', \'r\' );
if ( ! $gitium_lock || flock( $gitium_lock, LOCK_EX | LOCK_NB ) ) {
	$upgrading = 0;
}
if ( $gitium_lock ) {
	fclose( $gitium_lock );
}
';
}

// Called when a plugin or theme update starts, after WordPress enabled the maintenance mode
function gitium_protect_maintenance_mode() {
	global $wp_filesystem;
	static $marked = false;

	if ( ! gitium_hold_maintenance_lock() ) {
		return;
	}
	// the changes of the update are pushed when it completes, until then they are pending
	if ( ! $marked ) {
		update_option( 'gitium_push_pending', time() );
		delete_transient( 'gitium_push_pending_check' );
		$marked = true;
	}

	$file = ABSPATH . '.maintenance';
	clearstatcache( true, $file );
	if ( ! file_exists( $file ) ) {
		return;
	}
	$content = @file_get_contents( $file );
	if ( false === $content || false !== strpos( $content, GITIUM_MAINTENANCE_MARK ) ) {
		return;
	}
	$upgrading = preg_match( '/\$upgrading\s*=\s*(\d+)/', $content, $matches ) ? (int) $matches[1] : time();
	$content   = gitium_maintenance_file_content( $upgrading );
	// write it the way WordPress wrote it
	if ( is_object( $wp_filesystem ) && $wp_filesystem->put_contents( $wp_filesystem->abspath() . '.maintenance', $content, FS_CHMOD_FILE ) ) {
		return;
	}
	@file_put_contents( $file, $content );
}

// The .maintenance file left by a killed update doesn't block the site, remove it
function gitium_remove_stale_maintenance_file() {
	$file = ABSPATH . '.maintenance';
	if ( ! file_exists( $file ) ) {
		return;
	}
	$content = @file_get_contents( $file );
	if ( false === $content || false === strpos( $content, GITIUM_MAINTENANCE_MARK ) || gitium_maintenance_lock_is_held() ) {
		return;
	}
	if ( @unlink( $file ) ) {
		// wp_maintenance() loaded the file and set $upgrading, WordPress would show the
		// "An automated WordPress update has failed to complete" nag for it
		unset( $GLOBALS['upgrading'] );
	}
}

/*
 * Retries a merge that couldn't get the lock, from WP-Cron. The webhook loads WordPress with SHORTINIT,
 * without WP-Cron: there, an option asks the next request that loads WordPress to schedule it.
 */
function gitium_schedule_merge_retry() {
	if ( ! function_exists( 'wp_schedule_single_event' ) ) {
		update_option( 'gitium_merge_retry', time() );
		return;
	}
	if ( ! wp_next_scheduled( 'gitium_merge_retry' ) ) {
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'gitium_merge_retry' );
	}
}

function gitium_schedule_requested_merge_retry() {
	if ( get_option( 'gitium_merge_retry' ) ) {
		delete_option( 'gitium_merge_retry' );
		gitium_schedule_merge_retry();
	}
}
add_action( 'init', 'gitium_schedule_requested_merge_retry' );

/*
 * Commits the local changes and merges. The changes are committed by plugin and theme, like the auto-push
 * does: a retried auto-push (e.g. a plugin deleted while another merge ran) keeps its commit messages.
 */
function gitium_merge_retry() {
	global $git;

	gitium_load_deploy_key();
	$commits = function() {
		return gitium_group_commit_modified_plugins_and_themes();
	};
	if ( gitium_merge_and_push( $commits ) ) {
		error_log( 'gitium: the retried merge was pushed' );
	} else {
		error_log( 'gitium: the retried merge failed: ' . $git->get_last_error() );
	}
}
add_action( 'gitium_merge_retry', 'gitium_merge_retry' );

/*
 * The local commits of a merge interrupted too long ago are kept on a 'merge_local-<UTC time>' branch,
 * not merged (see Git_Wrapper::_restore_killed_merge()): an admin notice shows them until the branch is
 * deleted. Runs from the webhook too (SHORTINIT): only options.
 */
function gitium_record_kept_merge_commits( $branch, $count ) {
	$kept            = (array) get_option( 'gitium_kept_merge_commits', array() );
	$kept[ $branch ] = (int) $count;
	update_option( 'gitium_kept_merge_commits', $kept );
}
add_action( 'gitium_kept_interrupted_merge_commits', 'gitium_record_kept_merge_commits', 10, 2 );

/*
 * "Merge and push" button of the notice: merges the commits kept on $branch like "Merge & Push" does,
 * their version winning on conflicts (accept-mine), then deletes the branch. The local changes are
 * committed first and picked after them, as they are newer. Returns array( $success, $message ).
 */
function gitium_merge_kept_commits( $branch ) {
	global $git;

	$kept = gitium_kept_merge_commits();
	if ( ! isset( $kept[ $branch ] ) ) {
		return array( false, 'There are no kept commits on this branch.' );
	}
	$commits = $git->get_unmerged_commits( $branch );
	if ( false === $commits ) {
		return array( false, 'Could not read the kept commits: ' . $git->get_last_error() );
	}

	if ( ! gitium_enable_maintenance_mode() ) {
		return array( false, 'Could not enable the maintenance mode.' );
	}
	$current_user = wp_get_current_user();
	if ( $git->is_dirty() && $git->add() > 0 ) {
		$commitmsg = sprintf( 'Merged changes from %s on %s', get_site_url(), date( 'm.d.Y' ) );
		if ( ! $git->commit( $commitmsg, $current_user->display_name, $current_user->user_email ) ) {
			gitium_disable_maintenance_mode();
			return array( false, 'Could not commit the local changes: ' . $git->get_last_error() );
		}
	}
	// the merge picks them in this order: the kept commits, then the newer local ones
	$merged = gitium_merge_and_push( array_merge( array_keys( $commits ), array_reverse( $git->get_ahead_commits() ) ) );
	gitium_disable_maintenance_mode();
	if ( ! $merged ) {
		return array( false, 'Merge failed: ' . $git->get_last_error() );
	}

	$git->delete_branch( $branch );
	gitium_kept_merge_commits();
	error_log( sprintf( "gitium: %s merged and pushed the %d kept commits of the '%s' branch", $current_user->user_login, count( $commits ), $branch ) );
	return array( true, sprintf( 'The %d kept commits were merged and pushed.', count( $commits ) ) );
}

// The kept branches that still exist and have commits to merge: array( branch => number of commits ).
// A branch whose changes are all on the local branch (e.g. merged by hand) is deleted: nothing is lost.
function gitium_kept_merge_commits() {
	global $git;

	$kept = (array) get_option( 'gitium_kept_merge_commits', array() );
	if ( empty( $kept ) ) {
		return array();
	}
	$existing = array();
	foreach ( $kept as $branch => $count ) {
		if ( ! $git->branch_exists( $branch ) ) {
			continue;
		}
		$unmerged = $git->get_unmerged_commits( $branch );
		if ( array() === $unmerged && $git->delete_branch( $branch ) ) {
			error_log( "gitium: deleted the '$branch' branch, its kept commits are merged" );
			continue;
		}
		$existing[ $branch ] = ( false === $unmerged ) ? $count : count( $unmerged );
	}
	if ( count( $existing ) != count( $kept ) ) {
		if ( empty( $existing ) ) {
			delete_option( 'gitium_kept_merge_commits' );
		} else {
			update_option( 'gitium_kept_merge_commits', $existing );
		}
	}
	return $existing;
}

/*
 * Whether the changes of the last plugin or theme update were not pushed: the update was interrupted
 * or its push failed. Returns false while an update is running. It's called on every admin page, so
 * the result of the git commands is cached for a minute.
 */
function gitium_has_pending_push() {
	global $git;

	if ( ! get_option( 'gitium_push_pending' ) || gitium_maintenance_lock_is_held() ) {
		return false;
	}
	$pending = get_transient( 'gitium_push_pending_check' );
	if ( false === $pending ) {
		$pending = ( $git->get_remote_tracking_branch() && ( $git->get_ahead_commits() || $git->get_local_changes() ) ) ? 1 : 0;
		set_transient( 'gitium_push_pending_check', $pending, MINUTE_IN_SECONDS );
	}
	if ( $pending ) {
		return true;
	}
	// nothing left to push
	delete_option( 'gitium_push_pending' );
	delete_transient( 'gitium_push_pending_check' );
	return false;
}

/*
 * Reverts the last commit and pushes the revert, only if the last commit is still the one the user
 * confirmed ($expected_hash): new commits (webhook merges, auto-push) can land after the page was loaded.
 * Runs under the merge lock, so it doesn't touch the repo while a merge is in progress.
 * Returns array( $success, $message ).
 */
function gitium_revert_last_commit( $expected_hash ) {
	global $git;

	$expected_hash = (string) $expected_hash;
	if ( '' === $expected_hash ) {
		return array( false, 'No commit to revert was given.' );
	}

	// a short wait: the revert and the push must finish before the web request is killed
	$lock = gitium_acquire_merge_lock( 10 );
	if ( ! $lock ) {
		return array( false, 'Another Gitium operation is in progress, please try again.' );
	}

	$commits = $git->get_last_commits( 1 );
	if ( empty( $commits ) ) {
		gitium_release_merge_lock( $lock );
		return array( false, 'No commits to revert.' );
	}

	// cast: an all-digit short hash becomes an int array key
	$commit_hash = (string) key( $commits );
	if ( ! hash_equals( $commit_hash, $expected_hash ) ) {
		gitium_release_merge_lock( $lock );
		return array( false, 'The latest commit changed since the page was loaded. Please review and try again.' );
	}

	$reverted = $git->revert_commit( $commit_hash );
	$pushed   = $reverted && $git->push();
	$error    = $git->get_last_error();

	gitium_release_merge_lock( $lock );

	if ( ! $reverted ) {
		return array( false, 'Could not revert commit: ' . $error );
	}
	if ( ! $pushed ) {
		return array( false, 'Revert commit created locally but push failed: ' . $error );
	}
	return array( true, 'Commit `' . $commit_hash . '` reverted and pushed successfully.' );
}

function gitium_check_after_event( $plugin, $event = 'activation' ) {
	global $git;

	if ( 'gitium/gitium.php' == $plugin ) { return; } // do not hook on activation of this plugin

	if ( $git->is_dirty() ) {
		$versions = gitium_update_versions();
		if ( isset( $versions['plugins'][ $plugin ] ) ) {
			$name    = $versions['plugins'][ $plugin ]['name'];
			$version = $versions['plugins'][ $plugin ]['version'];
		} else {
			$name = $plugin;
		}
		gitium_auto_push( _gitium_format_message( $name, $version, "after $event of" ) );
	}
}

function gitium_update_remote_tracking_branch() {
	global $git;
	$remote_branch = $git->get_remote_tracking_branch();
	set_transient( 'gitium_remote_tracking_branch', $remote_branch );

	return $remote_branch;
}

function _gitium_get_remote_tracking_branch( $update_transient = false ) {
	if ( ! $update_transient && ( false !== ( $remote_branch = get_transient( 'gitium_remote_tracking_branch' ) ) ) ) {
		return $remote_branch;
	} else {
		return gitium_update_remote_tracking_branch();
	}
}

function gitium_update_is_status_working() {
	global $git;
	$is_status_working = $git->is_status_working();
	set_transient( 'gitium_is_status_working', $is_status_working );
	return $is_status_working;
}

function _gitium_is_status_working( $update_transient = false ) {
	if ( ! $update_transient && ( false !== ( $is_status_working = get_transient( 'gitium_is_status_working' ) ) ) ) {
		return $is_status_working;
	} else {
		return gitium_update_is_status_working();
	}
}

function _gitium_status( $update_transient = false ) {
	global $git;

	if ( ! $update_transient && ( false !== ( $changes = get_transient( 'gitium_uncommited_changes' ) ) ) ) {
		return $changes;
	}

	$git_version = get_transient( 'gitium_git_version' );
	if ( false === $git_version ) {
		set_transient( 'gitium_git_version', $git->get_version() );
	}

	if ( $git->is_status_working() && $git->get_remote_tracking_branch() ) {
		if ( ! $git->fetch_ref() ) {
			set_transient( 'gitium_remote_disconnected', gitium_fetch_error_message() );
			gitium_schedule_remote_recheck();
		} else {
			delete_transient( 'gitium_remote_disconnected' );
		}
		$changes = $git->status();
	} else {
		delete_transient( 'gitium_remote_disconnected' );
		$changes = array();
	}

	set_transient( 'gitium_uncommited_changes', $changes, 12 * 60 * 60 ); // cache changes for half-a-day
	return $changes;
}

// The "Could not connect to remote repository" notice is only refreshed when
// someone opens the Gitium status page, so a short remote outage would keep it
// (and the disabled "Save changes" button) around forever. While the notice is
// set, retry the fetch from WP-Cron until it works again.
function gitium_schedule_remote_recheck() {
	if ( ! wp_next_scheduled( 'gitium_remote_recheck' ) ) {
		wp_schedule_single_event( time() + GITIUM_REMOTE_RECHECK_INTERVAL, 'gitium_remote_recheck' );
	}
}

// the notice and the Save button treat an empty message as "connected"
function gitium_fetch_error_message() {
	global $git;
	$error = $git->get_last_error();
	return $error ? $error : 'git fetch origin failed';
}

// The deploy key is loaded by Gitium_Admin, which only exists on admin
// requests. WP-Cron and admin-post.php (on multisite) need to load it here.
function gitium_load_deploy_key() {
	global $git;
	if ( defined( 'GIT_KEY_FILE' ) && GIT_KEY_FILE ) {
		return; // the key file is used directly
	}
	// get_option() rather than gitium_get_keypair(): never generate a new key here
	$keypair = get_option( 'gitium_keypair', false );
	if ( $keypair ) {
		$git->set_key( $keypair[1] );
	}
}

// Fetches once to see whether the remote is back. Returns true when the notice is gone.
function gitium_recheck_remote_connection() {
	global $git;

	if ( ! get_transient( 'gitium_remote_disconnected' ) ) {
		return true;
	}
	if ( ! $git->get_remote_tracking_branch() ) { // the repository is no longer configured
		delete_transient( 'gitium_remote_disconnected' );
		return true;
	}
	gitium_load_deploy_key();

	$lock = gitium_acquire_merge_lock( 0 ); // never wait: a save or a merge is more important
	if ( ! $lock ) {
		gitium_schedule_remote_recheck();
		return false;
	}
	$fetched = $git->fetch_ref();
	$error   = gitium_fetch_error_message();
	gitium_release_merge_lock( $lock );

	if ( ! $fetched ) {
		set_transient( 'gitium_remote_disconnected', $error );
		gitium_schedule_remote_recheck();
		return false;
	}
	_gitium_status( true ); // the remote is back: clear the notice and refresh the changes once
	return true;
}

function gitium_remote_recheck() {
	gitium_recheck_remote_connection();
}
add_action( 'gitium_remote_recheck', 'gitium_remote_recheck' );

function _gitium_ssh_encode_buffer( $buffer ) {
	$len = strlen( $buffer );
	if ( ord( $buffer[0] ) & 0x80 ) {
		$len++;
		$buffer = "\x00" . $buffer;
	}
	return pack( 'Na*', $len, $buffer );
}

function _gitium_generate_keypair() {
	$rsa_key = openssl_pkey_new(
		array(
			'private_key_bits' => 4096, // GitHub rejects RSA keys shorter than 3072 bits
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
		)
	);

	try {
		$private_key = openssl_pkey_get_private( $rsa_key );
		$try = openssl_pkey_export( $private_key, $pem ); //Private Key
		if (!$try)
			return false;
	} catch (Exception $e) {
		return false;
	}

	$key_info   = openssl_pkey_get_details( $rsa_key );
	$buffer     = pack( 'N', 7 ) . 'ssh-rsa' .
					_gitium_ssh_encode_buffer( $key_info['rsa']['e'] ) .
					_gitium_ssh_encode_buffer( $key_info['rsa']['n'] );
	$public_key = 'ssh-rsa ' . base64_encode( $buffer ) . ' gitium@' . parse_url( get_home_url(), PHP_URL_HOST );

	return array( $public_key, $pem );
}

function gitium_get_keypair( $generate_new_keypair = false ) {
	if ( $generate_new_keypair ) {
		$keypair = _gitium_generate_keypair();
		delete_option( 'gitium_keypair' );
		add_option( 'gitium_keypair', $keypair, '', false );
	}
	if ( false === ( $keypair = get_option( 'gitium_keypair', false ) ) ) {
		$keypair = _gitium_generate_keypair();
		add_option( 'gitium_keypair', $keypair, '', false );
	}
	return $keypair;
}

function _gitium_generate_webhook_key() {
	return md5( str_shuffle( 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789.()[]{}-_=+!@#%^&*~<>:;' ) );
}

function gitium_get_webhook_key( $generate_new_webhook_key = false ) {
	if ( $generate_new_webhook_key ) {
		$key = _gitium_generate_webhook_key();
		delete_option( 'gitium_webhook_key' );
		add_option( 'gitium_webhook_key', $key, '', false );
		return $key;
	}
	if ( false === ( $key = get_option( 'gitium_webhook_key', false ) ) ) {
		$key = _gitium_generate_webhook_key();
		add_option( 'gitium_webhook_key', $key, '', false );
	}
	return $key;
}

function gitium_get_webhook() {
	if ( defined( 'GIT_WEBHOOK_URL' ) && GIT_WEBHOOK_URL ) { return GIT_WEBHOOK_URL; }
	$key = gitium_get_webhook_key();
	$url = add_query_arg( 'key', $key, plugins_url( 'gitium-webhook.php', __FILE__ ) );
	return apply_filters( 'gitium_webhook_url', $url, $key );
}

function gitium_admin_init() {
	global $git;

	$git_version = get_transient( 'gitium_git_version' );
	if ( false === $git_version ) {
		set_transient( 'gitium_git_version', $git->get_version() );
	}
}
add_action( 'admin_init', 'gitium_admin_init' );

add_action('admin_enqueue_scripts', 'enqueue_script_for_gitium_page');
function enqueue_script_for_gitium_page($hook) {
    // Check if the current page is your plugin's settings page
    if ((isset($_GET['page']) && $_GET['page'] === 'gitium/gitium.php') || (isset($_GET['page']) && $_GET['page'] === 'gitium/gitium-settings.php')) {
        // Enqueue your JavaScript file
        wp_enqueue_script(
            'my-plugin-script',  // Handle for the script
            plugin_dir_url(__FILE__) . 'js/copy-to-clipboard.js',  // URL to the script
            array('jquery'),  // Dependencies
            '1.1',  // Version number 
            true    // Load in footer
        );
    }
}