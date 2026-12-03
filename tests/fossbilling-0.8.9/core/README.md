# Unmodified FOSSBilling 0.8.9 core files

`Servicedomain/Service.php` is the FOSSBilling 0.8.9 file `src/modules/Servicedomain/Service.php`, byte for byte.

- Source: https://github.com/FOSSBilling/FOSSBilling/blob/0.8.9/src/modules/Servicedomain/Service.php
- Commit: e594f8a5f91ea4cc905708f8dc1e42ccb752ed21
- SHA-256: `ecb702e286b8346052b5e4f8b337ef7dcac039be67813bc856bcf69b57da9f51`

`tests/CoreSecretFieldsTest.php` checks the hash, then runs the real `registrarToApiArray()` against this adapter. The file needs PHP 8.3 like FOSSBilling 0.8.9, so the CI lint step on PHP 8.2 skips this folder and the test is skipped there.
