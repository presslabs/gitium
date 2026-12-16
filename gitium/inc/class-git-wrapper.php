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

if (!defined('GITIGNORE'))
    define('GITIGNORE', <<<EOF
*.log
*.swp
*.back
*.bak
*.sql
*.sql.gz
~*

.htaccess
.maintenance

wp-config.php
sitemap.xml
sitemap.xml.gz
wp-content/uploads/
wp-content/blogs.dir/
wp-content/upgrade/
wp-content/backup-db/
wp-content/cache/
wp-content/backups/

wp-content/advanced-cache.php
wp-content/object-cache.php
wp-content/wp-cache-config.php
wp-content/db.php

wp-admin/
wp-includes/
/index.php
/license.txt
/readme.html

# de_DE
/liesmich.html

# it_IT
/LEGGIMI.txt
/licenza.html

# da_DK
/licens.html

# es_ES, es_PE
/licencia.txt

# hu_HU
/licenc.txt
/olvasdel.html

# sk_SK
/licencia-sk_SK.txt

# sv_SE
/licens-sv_SE.txt

/wp-activate.php
/wp-blog-header.php
/wp-comments-post.php
/wp-config-sample.php
/wp-cron.php
/wp-links-opml.php
/wp-load.php
/wp-login.php
/wp-mail.php
/wp-settings.php
/wp-signup.php
/wp-trackback.php
/xmlrpc.php
EOF
);


class Git_Wrapper {

	private $last_error = '';
	private $gitignore  = GITIGNORE;

	private $repo_dir = '';
	private $private_key = '';

	// stale locks are looked for once per request, before the first git command
	private $locks_checked = false;

	// the local commits of a merge killed longer ago are not replayed: see _restore_killed_merge()
	const KILLED_MERGE_MAX_AGE = 3600;

	function __construct( $repo_dir ) {
		$this->repo_dir = $repo_dir;
	}

	function _rrmdir( $dir ) {
		if ( empty( $dir ) || ! is_dir( $dir ) ) {
			return false;
		}

		$files = array_diff( scandir( $dir ), array( '.', '..' ) );
		foreach ( $files as $file ) {
			$filepath = realpath("$dir/$file");
			( is_dir( $filepath ) ) ? $this->_rrmdir( $filepath ) : unlink( $filepath );
		}
		return rmdir( $dir );
	}

	function _log(...$args) {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) { return; }

		$output = '';
		if (isset($args) && $args) foreach ( $args as $arg ) {
			$output .= var_export($arg, true).'/n/n';
		}

		if ($output) error_log($output);
	}

	function _git_temp_key_file() {
		$key_file = tempnam( sys_get_temp_dir(), 'ssh-git' );
		return $key_file;
	}

	function set_key( $private_key ) {
		$this->private_key = $private_key;
	}

	private function get_env() {
		$env      = array(
			'HOME' => getenv( 'HOME' ),
		);
		$key_file = null;

		if ( defined( 'GIT_SSH' ) && GIT_SSH ) {
			$env['GIT_SSH'] = GIT_SSH;
		} else {
			$env['GIT_SSH'] = dirname( __FILE__ ) . '/ssh-git';
		}

		if ( defined( 'GIT_KEY_FILE' ) && GIT_KEY_FILE ) {
			$env['GIT_KEY_FILE'] = GIT_KEY_FILE;
		} elseif ( $this->private_key ) {
			$key_file = $this->_git_temp_key_file();
			chmod( $key_file, 0600 );
			file_put_contents( $key_file, $this->private_key );
			$env['GIT_KEY_FILE'] = $key_file;
		}

		return $env;
	}

	protected function _call(...$args) {
		// a git process killed with an earlier request can leave the index or a ref locked, and a merge
		// killed in the middle can leave a cherry-pick in progress
		if ( ! $this->locks_checked ) {
			$this->locks_checked = true;
			$this->remove_stale_locks();
			$this->check_killed_merge();
		}

		$args     = join( ' ', array_map( 'escapeshellarg', $args ) );
		$return   = -1;
		$response = array();
		$env      = $this->get_env();

		$git_bin_path = apply_filters( 'gitium_git_bin_path', '' );
		$cmd = "{$git_bin_path}git $args 2>&1";

		$proc = proc_open(
			$cmd,
			array(
				0 => array( 'pipe', 'r' ),  // stdin
				1 => array( 'pipe', 'w' ),  // stdout
			),
			$pipes,
			$this->repo_dir,
			$env
		);
		if ( is_resource( $proc ) ) {
			fclose( $pipes[0] );
			while ( $line = fgets( $pipes[1] ) ) {
				$response[] = rtrim( $line, "\n\r" );
			}
			$return = (int)proc_close( $proc );
		}
		$this->_log( "$return $cmd", join( "\n", $response ) );
		if ( ! defined( 'GIT_KEY_FILE' ) && isset( $env['GIT_KEY_FILE'] ) ) {
			unlink( $env['GIT_KEY_FILE'] );
		}
		if ( 0 != $return ) {
			$this->last_error = join( "\n", $response );
		} else {
			$this->last_error = null;
		}
		return array( $return, $response );
	}

	function set_last_error( $error ) {
		$this->last_error = $error;
	}

	function get_last_error() {
		return $this->last_error;
	}

	function can_exec_git() {
		list( $return, ) = $this->_call( 'version' );
		return ( 0 == $return );
	}

	function is_status_working() {
		list( $return, ) = $this->_call( 'status', '-s' );
		return ( 0 == $return );
	}

	function get_version() {
		list( $return, $version ) = $this->_call( 'version' );
		if ( 0 != $return ) { return ''; }
		if ( ! empty( $version[0] ) ) {
			return substr( $version[0], 12 );
		}
		return '';
	}

	// git rev-list @{u}..
	function get_ahead_commits() {
		list( , $commits ) = $this->_call( 'rev-list', '@{u}..' );
		return $commits;
	}

	// git rev-list ..@{u}
	function get_behind_commits() {
		list( , $commits  ) = $this->_call( 'rev-list', '..@{u}' );
		return $commits;
	}

	function init() {
		file_put_contents( "$this->repo_dir/.gitignore", $this->gitignore );
		list( $return, ) = $this->_call( 'init' );
		$this->_call( 'config', 'user.email', 'gitium@presslabs.com' );
		$this->_call( 'config', 'user.name', 'Gitium' );
		$this->_call( 'config', 'push.default', 'matching' );
		return ( 0 == $return );
	}

	function is_dot_git_dir( $dir ) {
		$realpath   = realpath( $dir );
		$git_config = realpath( $realpath . '/config' );
		$git_index  = realpath( $realpath . '/index' );
		if ( ! empty( $realpath ) && is_dir( $realpath ) && file_exists( $git_config ) && file_exists( $git_index ) ) {
			return true;
		}
		return false;
	}

	function cleanup() {
		$dot_git_dir = realpath( $this->repo_dir . '/.git' );
		if ( $this->is_dot_git_dir( $dot_git_dir ) && $this->_rrmdir( $dot_git_dir ) ) {
			if ( WP_DEBUG ) {
				error_log( "Gitium cleanup successfull. Removed '$dot_git_dir'." );
			}
			return true;
		}
		if ( WP_DEBUG ) {
			error_log( "Gitium cleanup failed. '$dot_git_dir' is not a .git dir." );
		}
		return false;
	}

	function add_remote_url( $url ) {
		list( $return, ) = $this->_call( 'remote', 'add', 'origin', $url );
		return ( 0 == $return );
	}

	function get_remote_url() {
		list( , $response ) = $this->_call( 'config', '--get', 'remote.origin.url' );
		if ( isset( $response[0] ) ) {
			return $response[0];
		}
		return '';
	}

	function remove_remote() {
		list( $return, ) = $this->_call( 'remote', 'rm', 'origin');
		return ( 0 == $return );
	}

	function get_remote_tracking_branch() {
		list( $return, $response ) = $this->_call( 'rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{u}' );
		if ( 0 == $return ) {
			return $response[0];
		}
		return false;
	}

	function get_local_branch() {
		list( $return, $response ) = $this->_call( 'rev-parse', '--abbrev-ref', 'HEAD' );
		if ( 0 == $return ) {
			return $response[0];
		}
		return false;
	}

	function fetch_ref() {
		list( $return, ) = $this->_call( 'fetch', 'origin' );
		return ( 0 == $return );
	}

	protected function _resolve_merge_conflicts( $message ) {
		list( , $changes ) = $this->status( true );
		$this->_log( $changes );
		foreach ( $changes as $path => $change ) {
			if ( in_array( $change, array( 'UD', 'DD' ) ) ) {
				$this->_call( 'rm', $path );
				$message .= "\n\tConflict: $path [removed]";
			} elseif ( 'DU' == $change ) {
				$this->_call( 'add', $path );
				$message .= "\n\tConflict: $path [added]";
			} elseif ( in_array( $change, array( 'AA', 'UU', 'AU', 'UA' ) ) ) {
				$this->_call( 'checkout', '--theirs', $path );
				$this->_call( 'add', '--all', $path );
				$message .= "\n\tConflict: $path [local version]";
			}
		}
		$this->commit( $message );
	}

	function get_commit_message( $commit ) {
		list( $return, $response ) = $this->_call( 'log', '--format=%B', '-n', '1', $commit );
		return ( $return !== 0 ? false : join( "\n", $response ) );
	}

	private function strpos_haystack_array( $haystack, $needle, $offset=0 ) {
		if ( ! is_array( $haystack ) ) { $haystack = array( $haystack ); }

		foreach ( $haystack as $query ) {
			if ( strpos( $query, $needle, $offset) !== false ) { return true; }
		}
		return false;
	}

	private function cherry_pick( $commits ) {
		foreach ( $commits as $commit ) {
			if ( empty( $commit ) ) { return false; }

			list( $return, $response ) = $this->_call( 'cherry-pick', $commit );

			// abort the cherry-pick if the changes are already pushed
			if ( false !== $this->strpos_haystack_array( $response, 'previous cherry-pick is now empty' ) ) {
				$this->_call( 'cherry-pick', '--abort' );
				continue;
			}

			if ( $return != 0 ) {
				$this->_resolve_merge_conflicts( $this->get_commit_message( $commit ) );
			}
		}
	}

	function merge_with_accept_mine(...$commits) {
		do_action( 'gitium_before_merge_with_accept_mine' );

		if ( 1 == count($commits) && is_array( $commits[0] ) ) {
			$commits = $commits[0];
		}

		// a merge running in another request, or a cherry-pick that recover_killed_merge() couldn't abort
		if ( $this->_cherry_pick_in_progress() ) {
			return false;
		}

		// get the remote branch, e.g. origin/master
		$remote_branch = $this->get_remote_tracking_branch();
		if ( ! $remote_branch ) {
			return false; // the error of `git rev-parse @{u}` is kept, e.g. "no upstream configured"
		}

		// get the local branch
		$local_branch = $this->get_local_branch();
		if ( ! $local_branch ) {
			return false;
		}

		// a merge killed right after `git branch -m merge_local` leaves HEAD on 'merge_local': every
		// merge would fail on it, so give the local branch its name back
		if ( 'merge_local' == $local_branch ) {
			$local_branch = $this->_recover_local_branch( $remote_branch );
			if ( ! $local_branch ) {
				return false;
			}
		}

		// a 'merge_local' left by a merge that was killed would block the rename below: a recent one holds
		// local commits that were not picked yet, so it becomes the local branch again; an older one is
		// kept aside
		if ( 'merge_local' != $local_branch && $this->_branch_exists( 'merge_local' ) ) {
			$own_commits = $this->_restore_killed_merge( $local_branch, $remote_branch );
			if ( null === $own_commits ) {
				return false;
			}
			if ( is_array( $own_commits ) ) {
				$commits = array_merge( $commits, $own_commits );
			}
		}
		if ( 'merge_local' != $local_branch && $this->_branch_exists( 'merge_local' ) ) {
			$unmerged = count( (array) $this->get_unmerged_commits( 'merge_local' ) );

			$backup = 'merge_local-' . gmdate( 'YmdHis' );
			list( $return, ) = $this->_call( 'branch', '-m', 'merge_local', $backup );
			if ( $return != 0 ) {
				return false;
			}
			if ( $unmerged > 0 ) {
				error_log( "gitium: kept $unmerged local commits of an interrupted merge on the '$backup' branch, they are not merged and need to be checked by hand" );
				do_action( 'gitium_kept_interrupted_merge_commits', $backup, $unmerged );
			} else {
				error_log( "gitium: renamed the 'merge_local' branch left by a killed merge to '$backup', its commits are merged" );
			}
		}

		// get ahead commits
		$ahead_commits = $this->get_ahead_commits();

		// combine all commits with the ahead commits
		$commits = array_unique( array_merge( array_reverse( $commits ), $ahead_commits ) );
		$commits = array_reverse( $commits );

		// rename the local branch to 'merge_local'
		list( $return, ) = $this->_call( 'branch', '-m', 'merge_local' );
		if ( $return != 0 ) {
			return false;
		}

		// local branch set up to track remote branch
		list( $return, ) = $this->_call( 'branch', $local_branch, $remote_branch );
		if ( $return != 0 ) {
			$this->_restore_local_branch( $local_branch );
			return false;
		}

		// checkout to the $local_branch
		list( $return, ) = $this->_call( 'checkout', $local_branch );
		if ( $return != 0 ) {
			$this->_restore_local_branch( $local_branch );
			return false;
		}

		// the commits are committed outside the merge lock: one made by another request after the list
		// above (before the rename, or between the rename and the checkout) is on 'merge_local' only, and
		// would be deleted with it. Pick it too, after the others (it's the newest)
		$late_commits = $this->_unlisted_merge_local_commits( $remote_branch, $commits );
		if ( $late_commits ) {
			error_log( sprintf( "gitium: %d commits were made on 'merge_local' during the merge, they are merged too", count( $late_commits ) ) );
			$commits = array_merge( $commits, $late_commits );
		}

		// don't cherry pick if there are no commits
		if ( count( $commits ) > 0 ) {
			$this->cherry_pick( $commits );
		}

		// successfully_merged() runs `git status`, which clears the error of the merge
		$merge_error = $this->last_error;

		if ( $this->successfully_merged() ) { // git status without states: AA, DD, UA, AU ...
			// `branch -D` deletes commits that weren't picked: never delete one, keep the branch aside instead
			$unpicked = $this->_unlisted_merge_local_commits( $remote_branch, $commits );
			if ( $unpicked ) {
				$backup = 'merge_local-' . gmdate( 'YmdHis' );
				list( $return, ) = $this->_call( 'branch', '-m', 'merge_local', $backup );
				if ( $return == 0 ) {
					error_log( sprintf( "gitium: kept %d local commits that were not merged on the '%s' branch, they need to be checked by hand", count( $unpicked ), $backup ) );
					do_action( 'gitium_kept_interrupted_merge_commits', $backup, count( $unpicked ) );
				} else {
					error_log( "gitium: could not keep aside the 'merge_local' branch with commits that were not merged: " . $this->last_error );
				}
				return true;
			}
			// delete the 'merge_local' branch
			list( $return, ) = $this->_call( 'branch', '-D', 'merge_local' );
			if ( $return != 0 ) {
				error_log( "gitium: could not delete the 'merge_local' branch after a merge: " . $this->last_error );
			}
			return true;
		}

		// put the local branch back, without -f so that uncommitted edits are kept
		$this->_call( 'cherry-pick', '--abort' );
		$this->_call( 'checkout', 'merge_local' );
		$this->_call( 'branch', '-M', $local_branch );
		$this->last_error = $merge_error ?: __( 'Could not resolve the merge conflicts', 'gitium' );
		return false;
	}

	/**
	 * The commits of 'merge_local' that are neither on $remote_branch nor in $listed (the commits the
	 * merge picks, full or abbreviated hashes), oldest first. Before the merge 'merge_local' was the
	 * local branch, whose commits that are not on the remote are the ahead commits the merge picks: any
	 * other one was made by another request while the merge ran. The error of git is not kept: an empty
	 * list only makes the merge do what it did before.
	 */
	private function _unlisted_merge_local_commits( $remote_branch, $listed ) {
		$last_error = $this->last_error;
		list( $return, $response ) = $this->_call( 'rev-list', '--reverse', "$remote_branch..merge_local" );
		$this->last_error = $last_error;
		if ( $return != 0 ) {
			return array();
		}

		$unlisted = array();
		foreach ( $response as $hash ) {
			foreach ( $listed as $commit ) {
				if ( '' !== (string) $commit && 0 === strpos( $hash, (string) $commit ) ) {
					continue 2;
				}
			}
			$unlisted[] = $hash;
		}
		return $unlisted;
	}

	// rename 'merge_local' back to $local_branch after a failed merge, keeping the error that stopped it
	private function _restore_local_branch( $local_branch ) {
		$last_error = $this->last_error;
		$this->_call( 'branch', '-M', $local_branch );
		$this->last_error = $last_error;
	}

	/**
	 * Rename 'merge_local' (HEAD) back to the local branch of $remote_branch (origin/main -> main).
	 * The killed merge may have already created that branch from the remote one: it's replaced only
	 * if it has no commits of its own, otherwise it's left for someone to check by hand.
	 * Returns the name of the local branch, or false.
	 */
	private function _recover_local_branch( $remote_branch ) {
		$local_branch = preg_replace( '#^[^/]+/#', '', $remote_branch );

		if ( $this->_branch_exists( $local_branch ) ) {
			list( $return, $response ) = $this->_call( 'rev-list', '--count', "$remote_branch..$local_branch" );
			if ( $return != 0 ) {
				return false;
			}
			if ( 0 != (int) $response[0] ) {
				$this->last_error = sprintf( __( "HEAD is on the 'merge_local' branch of an interrupted merge and the '%s' branch has commits that are not on the remote; it needs to be checked by hand", 'gitium' ), $local_branch );
				return false;
			}
		}

		list( $return, ) = $this->_call( 'branch', '-M', $local_branch );
		if ( $return != 0 ) {
			return false;
		}
		error_log( "gitium: renamed the 'merge_local' branch left by a killed merge back to '$local_branch'" );
		return $local_branch;
	}

	/**
	 * Put back the 'merge_local' branch of a merge killed in the last hour, when it holds local commits
	 * that were not picked on $local_branch yet: the merge was killed between its cherry-picks, or its
	 * cherry-pick in progress was aborted. Without it the merge would keep it aside and push without them.
	 *
	 * An older 'merge_local' (or a packed one, after `git gc`) is left to be kept aside: replaying old
	 * commits with accept-mine could overwrite newer files of the remote.
	 *
	 * Returns the commits of $local_branch made since then (e.g. the local changes committed before this
	 * merge), to be picked after the ones of 'merge_local'; false when there is nothing to put back; null
	 * when it couldn't be put back, with the error kept: the merge must stop, not lose the commits.
	 */
	private function _restore_killed_merge( $local_branch, $remote_branch ) {
		$age = $this->_merge_local_age();
		if ( false === $age || $age > self::KILLED_MERGE_MAX_AGE ) {
			return false;
		}

		// the commits of 'merge_local' that are not on the local branch
		list( $return, $response ) = $this->_call( 'cherry', $local_branch, 'merge_local' );
		if ( $return != 0 ) {
			return null;
		}
		if ( ! preg_grep( '/^\+ /', $response ) ) {
			return false;
		}

		// the commits of the local branch that are neither on the remote nor in 'merge_local'
		list( $return, $response ) = $this->_call( 'cherry', 'merge_local', $local_branch, $remote_branch );
		if ( $return != 0 ) {
			return null;
		}
		$own_commits = array();
		foreach ( $response as $line ) {
			if ( '+ ' == substr( $line, 0, 2 ) ) {
				$own_commits[] = substr( $line, 2 );
			}
		}

		// without -f, so that the uncommitted edits are kept (the checkout fails if they would be lost)
		list( $return, ) = $this->_call( 'checkout', 'merge_local' );
		if ( $return == 0 ) {
			list( $return, ) = $this->_call( 'branch', '-M', $local_branch );
		}
		if ( $return != 0 ) {
			$this->last_error = sprintf( __( "The local commits of an interrupted merge are on the 'merge_local' branch and could not be put back on '%s'; it needs to be checked by hand: %s", 'gitium' ), $local_branch, $this->last_error );
			return null;
		}
		error_log( "gitium: put back the local commits of a killed merge from 'merge_local' on '$local_branch'" );
		return $own_commits;
	}

	private function _cherry_pick_in_progress() {
		clearstatcache( true, $this->repo_dir . '/.git/CHERRY_PICK_HEAD' );
		if ( ! file_exists( $this->repo_dir . '/.git/CHERRY_PICK_HEAD' ) ) {
			return false;
		}
		$this->last_error = __( 'A merge is in progress, try again in a few minutes', 'gitium' );
		return true;
	}

	function branch_exists( $branch ) {
		return $this->_branch_exists( $branch );
	}

	function delete_branch( $branch ) {
		list( $return, ) = $this->_call( 'branch', '-D', $branch );
		return ( 0 == $return );
	}

	// The commits of $branch that are not on the local branch (compared by their changes), oldest first:
	// array( hash => subject ), or false
	function get_unmerged_commits( $branch ) {
		list( $return, $response ) = $this->_call( 'cherry', '-v', 'HEAD', $branch );
		if ( 0 != $return ) {
			return false;
		}
		$commits = array();
		foreach ( $response as $line ) {
			if ( preg_match( '/^\+ ([0-9a-f]{40}) ?(.*)$/', $line, $match ) ) {
				$commits[ $match[1] ] = $match[2];
			}
		}
		return $commits;
	}

	// The files that the unmerged commits of $branch change and that were changed on the remote branch
	// since $branch was made: merging them with accept-mine replaces the newer versions of the remote
	function get_files_changed_on_both( $branch ) {
		$remote_branch = $this->get_remote_tracking_branch();
		$commits       = $this->get_unmerged_commits( $branch );
		if ( ! $remote_branch || empty( $commits ) ) {
			return array();
		}
		list( $return, $response ) = $this->_call( 'merge-base', $branch, $remote_branch );
		if ( 0 != $return ) {
			return array();
		}
		list( , $remote_files ) = $this->_call( 'diff', '--name-only', $response[0], $remote_branch );

		$files = array();
		foreach ( array_keys( $commits ) as $commit ) {
			list( , $changed ) = $this->_call( 'diff-tree', '--no-commit-id', '--name-only', '-r', $commit );
			$files = array_merge( $files, $changed );
		}
		return array_values( array_intersect( array_unique( $files ), $remote_files ) );
	}

	private function _branch_exists( $branch ) {
		list( $return, ) = $this->_call( 'rev-parse', '--verify', '--quiet', "refs/heads/$branch" );
		$this->last_error = null;
		return ( 0 == $return );
	}

	function successfully_merged() {
		list( , $response ) = $this->status( true );
		$changes = array_values( $response );
		return ( 0 == count( array_intersect( $changes, array( 'DD', 'AU', 'UD', 'UA', 'DU', 'AA', 'UU' ) ) ) );
	}

	function merge_initial_commit( $commit, $branch ) {
		list( $return, ) = $this->_call( 'branch', '-m', 'initial' );
		if ( 0 != $return ) {
			return false;
		}
		list( $return, ) = $this->_call( 'checkout', $branch );
		if ( 0 != $return ) {
			return false;
		}
		list( $return, ) = $this->_call(
			'cherry-pick', '--strategy', 'recursive', '--strategy-option', 'theirs', $commit
		);
		if ( $return != 0 ) {
			$this->_resolve_merge_conflicts( $this->get_commit_message( $commit ) );
			if ( ! $this->successfully_merged() ) {
				$this->_call( 'cherry-pick', '--abort' );
				$this->_call( 'checkout', 'initial' );
				return false;
			}
		}
		$this->_call( 'branch', '-D', 'initial' );
		return true;
	}

	function get_remote_branches() {
		list( , $response ) = $this->_call( 'branch', '-r' );
		$response = array_map( 'trim', $response );
		$response = array_map( function( $b ) { return str_replace( "origin/", "", $b ); }, $response );
		return $response;
	}

	function add(...$args) {
		if ( 1 == count($args) && is_array( $args[0] ) ) {
			$args = $args[0];
		}

		// staging the files of a cherry-pick in progress would let the next commit end it, with the
		// conflict markers in the files (it's aborted once its merge is over, see check_killed_merge())
		if ( $this->_cherry_pick_in_progress() ) {
			return 0;
		}
		// returns the number of files staged, 0 when git fails (e.g. the index.lock of another git
		// process that is still running): the callers commit only when it's more than 0, and the
		// error of git is kept for get_last_error()
		$params = array_merge( array( 'add', '-n', '--all' ), $args );
		list ( $return, $response ) = call_user_func_array( array( $this, '_call' ), $params );
		if ( 0 != $return ) {
			return 0;
		}
		// only the files, not the warnings that git writes to stderr (e.g. about line endings)
		$count = count( preg_grep( "/^(add|remove) '/", $response ) );

		$params = array_merge( array( 'add', '--all' ), $args );
		list ( $return, ) = call_user_func_array( array( $this, '_call' ), $params );
		if ( 0 != $return ) {
			return 0;
		}

		return $count;
	}

	function commit( $message, $author_name = '', $author_email = '' ) {
		$author = '';
		if ( $author_email ) {
			if ( empty( $author_name ) ) {
				$author_name = $author_email;
			}
			$author = "$author_name <$author_email>";
		}

		if ( ! empty( $author ) ) {
			list( $return, $response ) = $this->_call( 'commit', '-m', $message, '--author', $author );
		} else {
			list( $return, $response ) = $this->_call( 'commit', '-m', $message );
		}
		if ( $return !== 0 ) { return false; }

		list( $return, $response ) = $this->_call( 'rev-parse', 'HEAD' );

		return ( $return === 0 ) ? $response[0] : false;
	}

	function push( $branch = '' ) {
		if ( ! empty( $branch ) ) {
			list( $return, ) = $this->_call( 'push', '--porcelain', '-u', 'origin', $branch );
		} else {
			list( $return, ) = $this->_call( 'push', '--porcelain', '-u', 'origin', 'HEAD' );
		}
		return ( $return == 0 );
	}

	/*
	 * Get uncommited changes with status porcelain
	 * git status --porcelain
	 * It returns an array like this:
	 array(
		file => deleted|modified
		...
	)
	 */
	function get_local_changes() {
		list( $return, $response ) = $this->_call( 'status', '--porcelain'  );

		if ( 0 !== $return ) {
			return array();
		}
		$new_response = array();
		if ( ! empty( $response ) ) {
			foreach ( $response as $line ) :
				$work_tree_status = substr( $line, 1, 1 );
				$path = substr( $line, 3 );

				if ( ( '"' == $path[0] ) && ('"' == $path[strlen( $path ) - 1] ) ) {
					// git status --porcelain will put quotes around paths with whitespaces
					// we don't want the quotes, let's get rid of them
					$path = substr( $path, 1, strlen( $path ) - 2 );
				}

				if ( 'D' == $work_tree_status ) {
					$action = 'deleted';
				} else {
					$action = 'modified';
				}
				$new_response[ $path ] = $action;
			endforeach;
		}
		return $new_response;
	}

	function get_uncommited_changes() {
		list( , $changes ) = $this->status();
		return $changes;
	}

	function local_status() {
		list( $return, $response ) = $this->_call( 'status', '-s', '-b', '-u' );
		if ( 0 !== $return ) {
			return array( '', array() );
		}

		$new_response = array();
		if ( ! empty( $response ) ) {
			$branch_status = array_shift( $response );
			foreach ( $response as $idx => $line ) :
				unset( $index_status, $work_tree_status, $path, $new_path, $old_path );

				if ( empty( $line ) ) { continue; } // ignore empty lines like the last item
				if ( '#' == $line[0] ) { continue; } // ignore branch status

				$index_status     = substr( $line, 0, 1 );
				$work_tree_status = substr( $line, 1, 1 );
				$path             = substr( $line, 3 );

				$old_path = '';
				$new_path = explode( '->', $path );
				if ( ( 'R' === $index_status ) && ( ! empty( $new_path[1] ) ) ) {
					$old_path = trim( $new_path[0] );
					$path     = trim( $new_path[1] );
				}
				$new_response[ $path ] = trim( $index_status . $work_tree_status . ' ' . $old_path );
			endforeach;
		}

		return array( $branch_status, $new_response );
	}

	function status( $local_only = false ) {
		list( $branch_status, $new_response ) = $this->local_status();

		if ( $local_only ) { return array( $branch_status, $new_response ); }

		$behind_count = 0;
		$ahead_count  = 0;
		if ( preg_match( '/## ([^.]+)\.+([^ ]+)/', $branch_status, $matches ) ) {
			$local_branch  = $matches[1];
			$remote_branch = $matches[2];

			list( , $response ) = $this->_call( 'rev-list', "$local_branch..$remote_branch", '--count' );
			$behind_count = (int)$response[0];

			list( , $response ) = $this->_call( 'rev-list', "$remote_branch..$local_branch", '--count' );
			$ahead_count = (int)$response[0];
		}

		if ( $behind_count ) {
			list( , $response ) = $this->_call( 'diff', '-z', '--name-status', "$local_branch~$ahead_count", $remote_branch );
			$response = explode( chr( 0 ), $response[0] );
			array_pop( $response );
			for ( $idx = 0 ; $idx < count( $response ) / 2 ; $idx++ ) {
				$file   = $response[ $idx * 2 + 1 ];
				$change = $response[ $idx * 2 ];
				if ( ! isset( $new_response[ $file ] ) ) {
					$new_response[ $file ] = "r$change";
				}
			}
		}
		return array( $branch_status, $new_response );
	}

	/*
	 * Checks if repo has uncommited changes
	 * git status --porcelain
	 */
	function is_dirty() {
		$changes = $this->get_uncommited_changes();
		return ! empty( $changes );
	}

	/**
	 * Return the last n commits
	 */
	function get_last_commits( $n = 20 ) {
		list( $return, $message )  = $this->_call( 'log', '-n', $n, '--pretty=format:%s' );
		if ( 0 !== $return ) { return false; }

		list( $return, $response ) = $this->_call( 'log', '-n', $n, '--pretty=format:%h|%an|%ae|%ad|%cn|%ce|%cd' );
		if ( 0 !== $return ) { return false; }

		foreach ( $response as $index => $value ) {
			$commit_info = explode( '|', $value );
			$commits[ $commit_info[0] ] = array(
				'subject'         => $message[ $index ],
				'author_name'     => $commit_info[1],
				'author_email'    => $commit_info[2],
				'author_date'     => $commit_info[3],
			);
			if ( $commit_info[1] != $commit_info[4] && $commit_info[2] != $commit_info[5] ) {
				$commits[ $commit_info[0] ]['committer_name']  = $commit_info[4];
				$commits[ $commit_info[0] ]['committer_email'] = $commit_info[5];
				$commits[ $commit_info[0] ]['committer_date']  = $commit_info[6];
			}
		}
		return $commits;
	}

	public function set_gitignore( $content ) {
		file_put_contents( $this->repo_dir . '/.gitignore', $content );
		return true;
	}

	public function get_gitignore() {
		return file_get_contents( $this->repo_dir . '/.gitignore' );
	}

	/**
	 * Remove files in .gitignore from version control
	 */
	function rm_cached( $path ) {
		// the path is a file name, not a pathspec: no globs (`*`, `?`, `[`), no options after `--`
		list( $return, ) = $this->_call( 'rm', '--cached', '--', ':(literal)' . $path );
		return ( $return == 0 );
	}

	/**
	 * Remove the `.git/index.lock` left behind by a git process that was killed with its request
	 * (e.g. by the PHP-FPM request_terminate_timeout): while it exists every git command that writes
	 * the index fails with "Unable to create '.../index.lock': File exists".
	 *
	 * Gitium runs git from PHP requests, which are ended long before $min_age seconds, so a lock
	 * that old has no running git behind it. Returns true if the lock was removed.
	 */
	function remove_stale_index_lock( $min_age = 600 ) {
		return $this->_remove_stale_lock( $this->repo_dir . '/.git/index.lock', $min_age );
	}

	/**
	 * Remove all the stale `*.lock` files that a killed git process can leave behind: besides the
	 * index, git locks every ref and file it rewrites (HEAD, branches, tags, remote-tracking
	 * branches, packed-refs, config, shallow), and while such a lock exists every git command
	 * that needs it fails with "Unable to create '...lock': File exists".
	 *
	 * Like for the index, a lock is stale when it's older than $min_age. This assumes that no git
	 * command runs longer than that (a very slow fetch from WP-CLI or cron could), and two requests
	 * that don't hold the merge lock could both find the same lock stale, the second one removing
	 * the lock a new git process has just taken. Both are unlikely and much less harmful than a
	 * stale lock that blocks every merge until someone removes it by hand.
	 *
	 * Runs once per request, before the first git command. Returns the number of removed locks.
	 */
	function remove_stale_locks( $min_age = 600 ) {
		$git_dir = $this->repo_dir . '/.git';

		// the locks of the index, HEAD, ORIG_HEAD, CHERRY_PICK_HEAD, config, packed-refs, shallow...
		// but not the one Gitium holds with flock() while it updates plugins and themes
		$locks = array();
		foreach ( glob( "$git_dir/*.lock" ) ?: array() as $lock ) {
			if ( 'gitium-maintenance.lock' != basename( $lock ) ) {
				$locks[] = $lock;
			}
		}

		// the locks of the branches, tags and remote-tracking branches, nested ones included
		try {
			if ( is_dir( "$git_dir/refs" ) ) {
				$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$git_dir/refs", FilesystemIterator::SKIP_DOTS ) );
				foreach ( $files as $file ) {
					if ( '.lock' == substr( $file->getFilename(), -5 ) ) {
						$locks[] = $file->getPathname();
					}
				}
			}
		} catch ( Exception $e ) {
			error_log( 'gitium: could not look for stale locks in refs/: ' . $e->getMessage() );
		}

		$removed = 0;
		foreach ( $locks as $lock ) {
			if ( $this->_remove_stale_lock( $lock, $min_age ) ) {
				$removed++;
			}
		}
		return $removed;
	}

	/**
	 * Look for what a merge killed with its request leaves: a cherry-pick in progress, a 'merge_local'
	 * branch (HEAD on it, or next to the half-merged local branch).
	 *
	 * The cherry-pick is aborted right away. It must be before the callers of the merge commit the local
	 * changes: `git add --all` and `git commit` would end the cherry-pick and commit its files with the
	 * conflict markers in them, which then get pushed. For 'merge_local', the merge is retried from WP-Cron
	 * without waiting for the next deploy: it puts back the local commits that were not merged yet, which
	 * it does only for a merge killed less than KILLED_MERGE_MAX_AGE ago.
	 *
	 * The merge lock tells whether a merge is still running: the system releases it when the process is
	 * killed. A merge that holds the lock calls recover_killed_merge() itself. It's only as reliable as
	 * the lock: every request must use the same lock file (see gitium_merge_lock_path()).
	 *
	 * Runs once per request, before the first git command. Returns true if a cherry-pick was aborted.
	 */
	function check_killed_merge() {
		$cherry_pick = file_exists( $this->repo_dir . '/.git/CHERRY_PICK_HEAD' );
		$merge_local = $this->_merge_local_age();
		$merge_local = ( false !== $merge_local && $merge_local <= self::KILLED_MERGE_MAX_AGE );
		if ( ( ! $cherry_pick && ! $merge_local ) || ! function_exists( 'gitium_acquire_merge_lock' ) ) {
			return false;
		}
		$lock = gitium_acquire_merge_lock( 0 );
		if ( ! $lock ) {
			return false; // a merge is running
		}
		$recovered = $cherry_pick ? $this->recover_killed_merge() : false;
		gitium_release_merge_lock( $lock );

		if ( $merge_local && function_exists( 'gitium_schedule_merge_retry' ) ) {
			gitium_schedule_merge_retry();
		}
		return ( true === $recovered );
	}

	// Seconds since 'merge_local' was created by `git branch -m`, false if there is none or it's packed
	private function _merge_local_age() {
		$ref = $this->repo_dir . '/.git/refs/heads/merge_local';
		clearstatcache( true, $ref );
		return file_exists( $ref ) ? time() - filemtime( $ref ) : false;
	}

	/**
	 * Abort a cherry-pick left in progress by a merge that was killed, to be called under the merge
	 * lock. The local commits it didn't pick are put back by the next merge (see _restore_killed_merge()).
	 * Returns true if it was aborted, false if there was none, null if it couldn't be aborted.
	 */
	function recover_killed_merge() {
		clearstatcache( true, $this->repo_dir . '/.git/CHERRY_PICK_HEAD' );
		if ( ! file_exists( $this->repo_dir . '/.git/CHERRY_PICK_HEAD' ) ) {
			return false;
		}

		list( $return, ) = $this->_call( 'cherry-pick', '--abort' );
		if ( $return != 0 ) {
			$this->last_error = __( 'The cherry-pick left by an interrupted merge could not be aborted; it needs to be checked by hand: ', 'gitium' ) . $this->last_error;
			error_log( 'gitium: ' . $this->last_error );
			return null;
		}
		error_log( 'gitium: aborted the cherry-pick left by a killed merge' );
		return true;
	}

	private function _remove_stale_lock( $lock, $min_age ) {
		clearstatcache( true, $lock );
		if ( ! file_exists( $lock ) ) {
			return false;
		}

		$age = time() - filemtime( $lock );
		if ( $age < $min_age || ! @unlink( $lock ) ) {
			return false;
		}
		error_log( "gitium: removed the stale '$lock' ({$age}s old), left by a git process that was killed" );
		return true;
	}

	function revert_commit( $commit_hash ) {
		list( $return, $response ) = $this->_call( 'rev-list', '--parents', '-n', '1', $commit_hash );
		if ( 0 !== $return || empty( $response ) ) {
			return false;
		}

		$args = array( 'revert', '--no-edit' );
		// a merge commit has more than one parent, revert it against the first one (mainline)
		if ( count( explode( ' ', $response[0] ) ) > 2 ) {
			array_push( $args, '-m', '1' );
		}
		$args[] = $commit_hash;

		list( $return, ) = $this->_call( ...$args );
		if ( 0 !== $return ) {
			// don't leave the working tree in a half reverted (conflicted) state
			$last_error = $this->last_error;
			$this->_call( 'revert', '--abort' );
			$this->last_error = $last_error;
			return false;
		}
		return true;
	}

	function remove_wp_content_from_version_control() {
		$process = proc_open(
			'rm -rf ' . ABSPATH . '/wp-content/.git',
			array(
				0 => array( 'pipe', 'r' ),  // stdin
				1 => array( 'pipe', 'w' ),  // stdout
			),
			$pipes
		);
		if ( is_resource( $process ) ) {
			fclose( $pipes[0] );
			proc_close( $process );
			return true;
		}
		return false;
	}
}

if ( ! defined( 'GIT_DIR' ) ) {
	define( 'GIT_DIR', dirname( WP_CONTENT_DIR ) );
}

# global is needed here for wp-cli as it includes/exec files inside a function scope
# this forces the context to really be global :\.
global $git;
$git = new Git_Wrapper( GIT_DIR );
