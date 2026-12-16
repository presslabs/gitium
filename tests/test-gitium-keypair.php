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

class Test_Gitium_Keypair extends WP_UnitTestCase {

	// GitHub rejects RSA keys shorter than 3072 bits ("Key is too short")
	function test_generated_key_is_long_enough_for_github() {
		list( $public_key, $private_key ) = _gitium_generate_keypair();

		$details = openssl_pkey_get_details( openssl_pkey_get_private( $private_key ) );
		$this->assertEquals( 4096, $details['bits'] );
		$this->assertStringStartsWith( 'ssh-rsa ', $public_key );
	}
}
