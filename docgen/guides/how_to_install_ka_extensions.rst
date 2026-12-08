How To Install Ka Extensions
============================

Ka Extensions is installed as a standard OpenCart 4 extension. The archive is called

::

    ka_extensions.ocmod.zip

Download the latest version from the `Releases <https://github.com/karapuzec/ka_extensions_oc4/releases>`_
page of the `GitHub repository <https://github.com/karapuzec/ka_extensions_oc4>`_.

.. note::

    OpenCart 4 uses the archive name as the extension code and the directory name
    (``extension/ka_extensions/``). Do not rename the archive.

Requirements
------------

OpenCart 4.1.0.3 or newer 4.1.x version (``store_version_min`` and ``store_version_max`` in
``install.json``). Older OpenCart 4 versions (4.0.x) are not supported.

Installation Steps
------------------

1. Log in to the admin area under an administrator account and upload the archive on the
   *Extensions > Installer* page.
2. In the list of installed extensions on the same page click the **Install** button next to
   *Ka Extensions*.
3. Open *Extensions > Modifications* and enable the *Ka Extensions Ocmod* modification.
4. Reload the *Modifications* page two times.

On the first load the *Modifications* page adds a few lines to ``system/framework.php``
(a backup copy ``framework.php.<random>.bak`` is saved next to it). Since then OpenCart loads
the OCMOD-modified copy of ``framework.php`` that starts kamod (see :doc:`ocmod`).

Verification
------------

- The *Ka Extensions* item appears in the *Extensions* menu. If it does not, reload the page
  or restart the browser.
- An ambulance icon appears in the admin header. A red counter on the icon shows the number
  of kamod errors (``kamod.errors.log`` in the logs directory).
- The storefront works.

The *Ka Extensions* page is always available to administrators with the *modify* permission
on the *User Permissions* page. Other user groups can be given access there as well.

Updating
--------

OpenCart 4 does not accept an archive of an extension that is already installed. Ka Extensions adds
the update of installed packages to the *Extensions > Installer* page. It works for Ka Extensions and
for any other package:

1. Upload the new archive with the same file name (``ka_extensions.ocmod.zip``). The stored archive is
   replaced, the version in the list is not changed yet. If the version in ``install.json`` of the stored
   archive differs from the installed version (in any direction), the **Update files** button is shown and the
   list shows the version of the new archive under the version of the installed one. If the versions are equal,
   the button and this version note are not shown.
2. Click the **Update files** button next to the package in the list of installed extensions.
   The directory of the extension is replaced by the files of the new archive, the version and other
   data of the package in the list are updated, the path records and the OCMOD modification of the
   package are updated (its status is kept) and the kamod cache is rebuilt.
3. If the package has an OCMOD modification, refresh the modifications on the *Extensions > Modifications* page.

The extensions installed on the Ka Extensions page, their settings, the permissions and the safe mode code
are not changed, so the modules based on Ka Extensions do not have to be uninstalled. Files that are not in
the archive are deleted from the directory of the extension (the ``active.kamod`` marker is kept).

The update works only when kamod is started: the *Ka Extensions Ocmod* modification is enabled and the
modifications are refreshed (steps 3 and 4 of the installation). Otherwise the core Extension Installer
answers ``Extension already installed!`` to the upload of the same archive and the **Update files** button is
not shown. The button is available in the versions of Ka Extensions that have it. Otherwise (the safe
mode, a version without the button) uninstall the modules based on Ka Extensions on the *Extensions > Ka Extensions*
page, uninstall and delete Ka Extensions on the *Extensions > Installer* page (see :doc:`removing_ka_extensions`),
upload and install the new archive as described above and install the modules again. Uninstalling a module deletes
its settings unless the module keeps them, save them before.
