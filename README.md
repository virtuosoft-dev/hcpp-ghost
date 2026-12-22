# hcpp-ghost
A plugin for Hestia Control Panel (via hestiacp-pluginable) that enables hosting a Ghost instance. With this plugin installed, a new Quick Installer option will appear. User accounts can host their own Ghost instance either in the root domain or as a subfolder installation. For instance, it is possible to run Ghost in the root domain while having NodeBB installed on the same domain in a subfolder (i.e. https://example.com/nodebb-forum) or vice versa.


## Requirements
- Hestia Control Panel 1.10 or newer (Quick Installer API)
- [HestiaCP-Pluginable](https://github.com/virtuosoft-dev/hestiacp-pluginable)
- [HCPP-NodeApp](https://github.com/virtuosoft-dev/hcpp-nodeapp) (PM2 process management)
- [HCPP-MySQL8](https://github.com/virtuosoft-dev/hcpp-mysql8): Ghost only supports MySQL 8, never MariaDB or SQLite
- NodeJS 22.24.0+, 24.24.0+ or 26.15.1+ (install under /opt/nvm; the highest compatible version is chosen by default)

Ghost itself is installed once into `/opt/ghost` (shared code and themes). Each site
keeps its own config and content in `~/web/<domain>/nodeapp` and is proxied by nginx
through the NodeApp template, running under the user's PM2. The Quick Installer forces
the MySQL 8 database host, so the account does not need to pick one.

## Installation
HCPP-Ghost requires an Ubuntu or Debian based installation of [Hestia Control Panel](https://hestiacp.com) in addition to an installation of [HestiaCP-Pluginable](https://github.com/virtuosoft-dev/hestiacp-pluginable), [HCPP-NodeApp](https://github.com/virtuosoft-dev/hcpp-nodeapp) *and* [HCPP-MySQL8](https://github.com/virtuosoft-dev/hcpp-mysql8) to function; please ensure that you have first installed pluginable on your Hestia Control Panel before proceeding. Clone the latest release version (i.e. replace **v2.0.0** below with the latest release version) to the ghost folder:

```
cd /usr/local/hestia/plugins
sudo git clone --branch v2.0.0 https://github.com/virtuosoft-dev/hcpp-ghost ghost
```

Note: It is important that the destination plugin folder name is `ghost`.

Be sure to logout and login again to your Hestia Control Panel as the admin user or, as admin, visit Server (gear icon) -> Configure -> Plugins -> Save; the plugin will immediately start installing depedencies in the background. 

A notification will appear under the admin user account indicating *"Ghost plugin has finished installing"* when complete. This may take awhile before the options appear in Hestia. You can force manual installation via:

```
cd /usr/local/hestia/plugins/ghost
sudo ./install
sudo touch "/usr/local/hestia/data/hcpp/installed/ghost"
```

## Support the creator
You can help this author's open source development endeavors by donating any amount to Stephen J. Carnam @ Virtuosoft. Your donation, no matter how large or small helps pay for essential time and resources to create MIT and GPL licensed projects that you and the world can benefit from. Click the link below to donate today :)
<div>
         

[<kbd> <br> Donate to this Project <br> </kbd>][KBD]


</div>


<!---------------------------------------------------------------------------->

[KBD]: https://virtuosoft.com/donate

https://virtuosoft.com/donate
