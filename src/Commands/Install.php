<?php

namespace RefinedDigital\CMS\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Process\Process;
use Validator;
use RuntimeException;
use PDO;
use Artisan;
use DB;
use Str;

class Install extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'refinedCMS:install-full';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Installs the CMS';

    protected $dbName = null;
    protected $dbUser = null;
    protected $dbPass = null;
    protected $dbPort = null;
    protected $userAdded = false;
    protected $siteName = null;
    protected $isDdev = false;

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $this->askQuestions();
        $this->regenerateKey();
        $this->createSymLink();
        $this->setupDb();
        $this->copyTemplates();
        $this->updatePackageJson();
        $this->setCache();
        $this->askCpanel();
        $this->publishConfigs();
        $this->setupMailgun();
        $this->addUser();
    }

    protected function askQuestions()
    {
        $helper = $this->getHelper('question');

        $this->isDdev = $this->detectDdev();

        // site name
        $question = new Question('Site Name?: ', false);
        $question->setValidator(function ($answer) {
            if(strlen($answer) < 1) {
                throw new RuntimeException('Site Name is required');
            }
            return $answer;
        });
        $question->setMaxAttempts(3);
        $siteName = $helper->ask($this->input, $this->output, $question);
        $this->siteName = $siteName;


        // ask for the url
        $defaultUrl = $this->isDdev ? ($this->getDdevUrl() ?? 'http://127.0.0.1:8000') : 'http://127.0.0.1:8000';
        $question = new Question('Site Url? ('.$defaultUrl.'): ', $defaultUrl);
        $question->setValidator(function($answer) {
            if (strlen($answer) < 1) {
                throw new RuntimeException('Site URL is required');
            }

            $siteBits = explode('.', $answer);
            if(count($siteBits) < 3) {
                throw new RuntimeException("Site url must contain a sub domain, domain and tdl, ie: www.domain.com\nYou supplied: ".$answer);
            }

            return $answer;
        });
        $question->setMaxAttempts(3);
        $siteUrl = $helper->ask($this->input, $this->output, $question);

        // if there is no http, then add the site url
        if(!is_numeric(strpos($siteUrl, 'http://')) && !is_numeric(strpos($siteUrl, 'https://'))) {
            $siteUrl = 'http://'.$siteUrl;
        }

        // database
        $this->setupDbDetails(false);


        $question = new ConfirmationQuestion('Do you want to send emails?: ', false);
        $mail = $helper->ask($this->input, $this->output, $question);

        $search = [
            '(APP_NAME=(.*?)\n)',
            '(APP_URL=(.*?)\n)',
            '(LOG_CHANNEL=(.*?)\n)',
            '(SESSION_DRIVER=(.*?)\n)',
            '(QUEUE_CONNECTION=(.*?)\n)',
            '(FILESYSTEM_DISK=(.*?)\n)',
        ];
        $replace = [
            "APP_NAME=\"".$siteName."\"\n",
            "APP_URL=".$siteUrl."\n",
            "LOG_CHANNEL=daily\n",
            "SESSION_DRIVER=file\n",
            "QUEUE_CONNECTION=sync\n",
            "FILESYSTEM_DISK=public\n",
        ];

        $emailDomain = null;
        $emailSecret = null;

        // email questions
        if ($mail == '1') {
            $search[] = '(MAIL_MAILER=(.*?)\n)';
            $search[] = '(MAIL_HOST=(.*?)\n)';
            $search[] = '(MAIL_PORT=(.*?)\n)';
            $search[] = '(MAIL_USERNAME=(.*?)\n)';
            $search[] = '(MAIL_FROM_NAME=(.*?)\n)';
            $search[] = '(MAIL_FROM_ADDRESS=(.*?)\n)';

            $replace[] = "MAIL_MAILER=smtp\n";
            $replace[] = "MAIL_HOST=smtp.sendgrid.net\n";
            $replace[] = "MAIL_PORT=587\n";
            $replace[] = "MAIL_USERNAME=apikey\n";

            $question = new Question('Domain? (mail.refinedcms.com): ', 'mail.refinedcms.com');
            $question->setValidator(function ($answer) {
                if(strlen($answer) < 1) {
                    throw new RuntimeException('SendGrid Domain is required');
                }
                return $answer;
            });
            $question->setMaxAttempts(3);
            $domain = $helper->ask($this->input, $this->output, $question);

            $replace[] = 'MAIL_FROM_NAME="'.$this->siteName."\"\n";
            $replace[] = 'MAIL_FROM_ADDRESS=no-reply@'.$domain."\n";


            $question = new Question('Mail Secret?: ', false);
            $question->setHidden(true);
            $question->setHiddenFallback(false);
            $question->setValidator(function ($answer) {
                if(strlen($answer) < 1) {
                    throw new RuntimeException('Mail Secret is required');
                }
                return $answer;
            });
            $question->setMaxAttempts(3);
            $secret = $helper->ask($this->input, $this->output, $question);

            $search[] = '(MAIL_PASSWORD=(.*?)\n)';
            $replace[] = "MAIL_PASSWORD=".$secret."\n";
        }


        $this->output->writeln('<info>Writing config</info>');
        // now do the search and replace on file strings
        $file = file_get_contents(app()->environmentFilePath());
        $file = preg_replace($search, $replace, $file);

        file_put_contents(app()->environmentFilePath(), $file);


        $this->output->writeln('<info>Finished writing config</info>');
    }

    protected function setupDbDetails($output = true)
    {
        $helper = $this->getHelper('question');

        if ($this->isDdev) {
            $this->output->writeln('<info>DDEV detected!</info>');
        }

        $databaseName = $this->isDdev ? 'db' : Str::slug('refined '.$this->siteName, '_');

        // database
        $question = new Question('Database? ('.$databaseName.'): ', $databaseName);
        $question->setValidator(function ($answer) {
            if(strlen($answer) < 1) {
                throw new RuntimeException('Database is required');
            }
            return $answer;
        });
        $dbName = $helper->ask($this->input, $this->output, $question);
        $dbName = Str::slug($dbName, '_');

        // database user
        $question = new Question('Database User?'.($this->isDdev ? ' (db)' : '').': ', $this->isDdev ? 'db' : false);
        $question->setValidator(function ($answer) {
            if(strlen($answer) < 1) {
                throw new RuntimeException('Database user is required');
            }
            return $answer;
        });
        $dbUser = $helper->ask($this->input, $this->output, $question);

        // database password
        $question = new Question('Database Password?'.($this->isDdev ? ' (db)' : '').': ', $this->isDdev ? 'db' : false);
        $question->setHidden(!$this->isDdev);
        $question->setHiddenFallback(false);
        $question->setValidator(function ($answer) {
            if(strlen($answer) < 1) {
                throw new RuntimeException('Database password is required');
            }
            return $answer;
        });
        $dbPassword = $helper->ask($this->input, $this->output, $question);

        // Ask for port if DDEV is detected
        if ($this->isDdev) {
            $question = new Question('Database Port? (3306): ', '3306');
            $question->setValidator(function ($answer) {
                if(strlen($answer) < 1) {
                    throw new RuntimeException('Database port is required');
                }
                if(!is_numeric($answer)) {
                    throw new RuntimeException('Database port must be numeric');
                }
                return $answer;
            });
            $this->dbPort = $helper->ask($this->input, $this->output, $question);
        }

        if ($output) {
            $this->output->writeln('<info>Writing db config</info>');
        }

        $envPath = app()->environmentFilePath();

        // now do the search and replace on file strings
        $file = file_get_contents($envPath);
        $search = [
            '(DB_DATABASE=(.*?)\n)',
            '(DB_USERNAME=(.*?)\n)',
            '(DB_PASSWORD=(.*?)\n)',
            '(DB_CONNECTION=(.*?)\n)',
        ];
        $replace = [
            "DB_DATABASE=".$dbName."\n",
            "DB_USERNAME=".$dbUser."\n",
            "DB_PASSWORD=\"".$dbPassword."\"\n",
            "DB_CONNECTION=mysql\n",
        ];

        $file = preg_replace($search, $replace, $file);

        // remove the commented out db files
        $search = [
            '# DB_HOST',
            '# DB_PORT',
            '# DB_DATABASE',
            '# DB_USERNAME',
            '# DB_PASSWORD',
            '#DB_HOST',
            '#DB_PORT',
            '#DB_DATABASE',
            '#DB_USERNAME',
            '#DB_PASSWORD',
        ];

        $replace = [
            'DB_HOST',
            'DB_PORT',
            'DB_DATABASE',
            'DB_USERNAME',
            'DB_PASSWORD',
            'DB_HOST',
            'DB_PORT',
            'DB_DATABASE',
            'DB_USERNAME',
            'DB_PASSWORD',
        ];

        $file = str_replace($search, $replace, $file);

        file_put_contents($envPath, $file);

        $this->dbName = $dbName;
        $this->dbUser = $dbUser;
        $this->dbPass = $dbPassword;
        if ($output) {
            $this->output->writeln('<info>Finished writing db config</info>');
        }
    }


    protected function setupDb()
    {
        $helper = $this->getHelper('question');

        // DDEV always provides the `db` database, so skip the prompt and migrate
        if ($this->isDdev) {
            $dbExists = true;
        } else {
            $question = new ConfirmationQuestion('Does the database already exist? ', false);
            $dbExists = $helper->ask($this->input, $this->output, $question);
        }

        if($dbExists) {
            // run migrations
            $this->output->writeln('<info>Run the migrations</info>');
            $newConfig = config()->get('database.connections.mysql');
            $newConfig['username'] = $this->dbUser;
            $newConfig['password'] = $this->dbPass;
            $newConfig['database'] = $this->dbName;
            config()->set('database.connections.temp', $newConfig);

            Artisan::call('migrate:install', [
                '--database' => 'temp'
            ]);

            $this->output->writeln('<info>Migrating the database</info>');
            Artisan::call('migrate', [
                '--path' => 'vendor/refineddigital/cms/src/Database/Migrations',
                '--database' => 'temp',
                '--force' => 1,
            ]);

            $this->output->writeln('<info>Seeding the database</info>');
            Artisan::call('db:seed', [
                '--class' => '\\RefinedDigital\\CMS\\Database\\Seeds\\RefinedDatabaseSeeder',
                '--database' => 'temp',
                '--force' => 1
            ]);
            return;
        }

        $this->output->writeln('<info>Installing the Database</info>');
        $db = new PDO('mysql:host='.$this->getPdoHost().';', $this->dbUser, $this->dbPass);
        $db->exec('CREATE DATABASE `'.$this->dbName.'`;');

        // run migrations
        $this->output->writeln('<info>Run the migrations</info>');
        $newConfig = config()->get('database.connections.mysql');
        $newConfig['username'] = $this->dbUser;
        $newConfig['password'] = $this->dbPass;
        $newConfig['database'] = $this->dbName;
        config()->set('database.connections.temp', $newConfig);

        Artisan::call('migrate:install', [
            '--database' => 'temp'
        ]);

        $this->output->writeln('<info>Migrating the database</info>');
        Artisan::call('migrate', [
            '--path' => 'vendor/refineddigital/cms/src/Database/Migrations',
            '--database' => 'temp',
            '--force' => 1,
        ]);

        $this->output->writeln('<info>Seeding the database</info>');
        Artisan::call('db:seed', [
            '--class' => '\\RefinedDigital\\CMS\\Database\\Seeds\\RefinedDatabaseSeeder',
            '--database' => 'temp',
            '--force' => 1
        ]);
    }

    protected function addUser()
    {
        $helper = $this->getHelper('question');

        $question = new ConfirmationQuestion('Do you want to add '.($this->userAdded ? 'another' : 'a').' User? ', false);

        if(!$helper->ask($this->input, $this->output, $question)) {
            return;
        }

        // first name
        $question = new Question('First Name: ', false);
        $question->setValidator(function ($answer) {
            if(strlen($answer) < 1) {
                throw new RuntimeException('First Name is required');
            }
            return $answer;
        });
        $first = $helper->ask($this->input, $this->output, $question);

        // last name
        $question = new Question('Last Name: ', false);
        $question->setValidator(function ($answer) {
            if(strlen($answer) < 1) {
                throw new RuntimeException('Last Name is required');
            }
            return $answer;
        });
        $last = $helper->ask($this->input, $this->output, $question);

        // email
        $question = new Question('Email: ', false);
        $question->setValidator(function ($answer) {
            $validator = Validator::make(['email' => $answer], [
                'email' => 'required|email'
            ]);

            if ($validator->fails()) {
                throw new RuntimeException('Email is required, and must be a valid email');
            }

            return $answer;
        });
        $email = $helper->ask($this->input, $this->output, $question);

        // password
        $question = new Question('Password: ', false);
        $question->setHidden(true);
        $question->setHiddenFallback(false);
        $question->setValidator(function ($answer) {
            $validator = Validator::make(['password' => $answer], [
                'password' => 'required|string|min:6',
            ]);

            if ($validator->fails()) {
                throw new RuntimeException('Password must be at least 6 characters');
            }
            return $answer;
        });
        $password = $helper->ask($this->input, $this->output, $question);

        // user level
        $question = new ChoiceQuestion('User Level: ', [1 => 'Super Admin', 2 => 'Admin', 3 => 'Member'], null);
        $question->setErrorMessage('User Level %s is invalid.');
        $userLevel = $helper->ask($this->input, $this->output, $question);
        $userLevelId = 3;
        switch($userLevel) {
            case 'Super Admin': $userLevelId = 1; break;
            case 'Admin': $userLevelId = 2; break;
        }

        $db = new PDO('mysql:host='.$this->getPdoHost().';', $this->dbUser, $this->dbPass);
        $db->exec('USE '.$this->dbName);

        // run migrations
        $newConfig = config()->get('database.connections.mysql');
        $newConfig['username'] = $this->dbUser;
        $newConfig['password'] = $this->dbPass;
        $newConfig['database'] = $this->dbName;
        config()->set('database.connections.temp', $newConfig);

        // create the user
        $data = [
            'created_at'    => "'".Carbon::now()."'",
            'updated_at'    => "'".Carbon::now()."'",
            'active'        => 1,
            'position'      => 0,
            'first_name'    => "'".$first."'",
            'last_name'     => "'".$last."'",
            'email'         => "'".$email."'",
            'password'      => "'".bcrypt($password)."'",
            'user_level_id' => $userLevelId
        ];

        $fields = [];
        $values = [];

        foreach ($data as $field => $value) {
            $fields[] = $field;
            $values[] = $value;
        }
        $sql = 'INSERT INTO users ('.implode(', ', $fields).') VALUES ('.implode(', ', $values).')';
        $db->exec($sql);

        $this->userAdded = true;
        $this->addUser();
    }

    protected function createSymLink()
    {
        $link = public_path('vendor/');
        $target = '../../../vendor/refineddigital/cms/assets/';

        // create the directories
        if (!is_dir($link)) {
            mkdir($link);
        }
        $link .= 'refined/';
        if (!is_dir($link)) {
            mkdir($link);
        }
        $link .= 'core';

        if (is_link($link)) {
            return;
        }

        if (! windows_os()) {
            return symlink($target, $link);
        }

        $mode = is_dir($target) ? 'J' : 'H';

        exec("mklink /{$mode} \"{$link}\" \"{$target}\"");
    }

    protected function linkStorage()
    {
        $link = public_path('storage');
        $target = '../storage/app/public/';

        if (is_link($link)) {
            return;
        }

        if (! windows_os()) {
            return symlink($target, $link);
        }

        $mode = is_dir($target) ? 'J' : 'H';

        exec("mklink /{$mode} \"{$link}\" \"{$target}\"");
    }

    protected function regenerateKey()
    {
        $process = new Process(['php artisan key:generate']);
        $process->run();
    }

    protected function setupComplete()
    {
        $this->output->writeln('<comment>Setup Complete!</comment>');
    }

    protected function copyTemplates()
    {
        $this->output->writeln('<info>Copying Templates</info>');
        $base = base_path('vendor/refineddigital/cms/src/Commands/defaults');

        $directories = [
            'views',
            'css',
            'js',
            'svg'
        ];

        foreach ($directories as $directory) {
            $dir = $base.'/'.$directory;
            if (is_dir(resource_path($directory))) {
                exec('rm -R '.resource_path($directory));
            }
            exec('cp -R '.$dir.' '.resource_path($directory));
        }

        if (file_exists(base_path('vite.config.js'))) {
            unlink(base_path('vite.config.js'));
        }
        file_put_contents(base_path('vite.config.js'), file_get_contents($base.'/vite.config.js'));

        if (file_exists(base_path('postcss.config.js'))) {
            unlink(base_path('postcss.config.js'));
        }
        file_put_contents(base_path('postcss.config.js'), file_get_contents($base.'/postcss.config.js'));

        if (file_exists(base_path('.prettierrc'))) {
            unlink(base_path('.prettierrc'));
        }
        file_put_contents(base_path('.prettierrc'), file_get_contents($base.'/.prettierrc'));

        if (file_exists(base_path('.php-cs-fixer.php'))) {
            unlink(base_path('.php-cs-fixer.php'));
        }
        file_put_contents(base_path('.php-cs-fixer.php'), file_get_contents($base.'/.php-cs-fixer.php'));

        // merge rather than replace, so workflows a site already has are kept
        exec('mkdir -p '.base_path('.github'));
        exec('cp -R '.$base.'/.github/. '.base_path('.github'));
        exec('cp -n '.$base.'/.gitlab-ci.yml '.base_path('.gitlab-ci.yml'));

        $this->updateHtaccess($base);
    }

    /**
     * Adds the compression, caching and security-header block to public/.htaccess.
     *
     * Laravel's own rules are left alone rather than overwritten, so a framework
     * update to the rewrite block arrives without us having to track it. The
     * block is delimited by markers and replaced wholesale on re-install, which
     * keeps this idempotent.
     */
    protected function updateHtaccess($base)
    {
        $this->output->writeln('<info>Updating .htaccess</info>');

        $source = $base.'/htaccess-additions.conf';
        $target = public_path('.htaccess');

        if (!file_exists($source)) {
            $this->output->writeln('<error>Missing htaccess-additions.conf, skipped</error>');

            return;
        }

        $block = trim(file_get_contents($source));
        $start = '# >>> refined cms defaults';
        $end = '# <<< refined cms defaults';

        if (!file_exists($target)) {
            // no laravel .htaccess to append to, so the block is all there is.
            // the site will not route without laravel's rewrite rules, but that
            // is a broken install rather than something to paper over here
            file_put_contents($target, $block."\n");
            $this->output->writeln('<comment>public/.htaccess did not exist, wrote the managed block only</comment>');

            return;
        }

        $contents = $this->insertHtaccessRedirects(file_get_contents($target), $base);

        if (str_contains($contents, $start) && str_contains($contents, $end)) {
            $pattern = '/'.preg_quote($start, '/').'.*?'.preg_quote($end, '/').'/s';
            // callback, not a replacement string: the block contains $1 from the
            // RewriteRule examples, which preg_replace would eat as a backreference
            $contents = preg_replace_callback($pattern, fn () => $block, $contents);
            $this->output->writeln('<info>Replaced the existing managed block</info>');
        } else {
            $contents = rtrim($contents)."\n\n".$block."\n";
            $this->output->writeln('<info>Appended the managed block</info>');

            // a project that already hand-rolled these will now have them twice.
            // harmless in apache, confusing to read, so say so rather than
            // guessing which copy was wanted
            if (preg_match('/mod_(headers|deflate|expires)\.c/', substr($contents, 0, -strlen($block)))) {
                $this->output->writeln('<comment>public/.htaccess already had compression or header rules of its own — check for duplicates outside the markers</comment>');
            }
        }

        file_put_contents($target, $contents);
    }

    /**
     * Drops the commented canonical-host redirects in above Laravel's rules.
     *
     * They have to land before the front-controller rule: in per-directory
     * context mod_rewrite re-runs the ruleset against the rewritten uri, so a
     * host redirect placed after it matches "index.php" and sends traffic to
     * https://host/index.php. RewriteEngine On is the anchor — it has been the
     * first directive in Laravel's rewrite block for as long as the file has
     * existed, and only comments are inserted, so nothing of Laravel's moves.
     */
    protected function insertHtaccessRedirects($contents, $base)
    {
        $source = $base.'/htaccess-redirects.conf';
        $start = '# >>> refined cms redirects';
        $end = '# <<< refined cms redirects';

        if (!file_exists($source)) {
            return $contents;
        }

        $block = rtrim(file_get_contents($source));

        if (str_contains($contents, $start) && str_contains($contents, $end)) {
            $pattern = '/[ \t]*'.preg_quote($start, '/').'.*?'.preg_quote($end, '/').'/s';

            // callback, not a replacement string: these templates are full of $1
            // from the RewriteRule examples, and preg_replace would treat each as
            // a backreference and silently blank it out on every re-install
            return preg_replace_callback($pattern, fn () => $block, $contents);
        }

        if (!preg_match('/^([ \t]*)RewriteEngine\s+On.*$/mi', $contents, $match, PREG_OFFSET_CAPTURE)) {
            $this->output->writeln('<comment>No "RewriteEngine On" found, skipped the redirect templates — add them by hand above the front controller rule</comment>');

            return $contents;
        }

        $at = $match[0][1] + strlen($match[0][0]);
        $this->output->writeln('<info>Added the commented redirect templates</info>');

        return substr($contents, 0, $at)."\n\n".$block."\n".substr($contents, $at);
    }

    private function copy($files, $dir, $public)
    {
        if (!is_dir(resource_path($public))) {
            mkdir(resource_path($public));
        }

        if (sizeof($files)) {
            try {
                foreach ($files as $file) {
                    $contents = file_get_contents($dir.$file);
                    file_put_contents(resource_path($public.'/'.$file), $contents);
                }
            } catch(\Exception $e) {
                $this->output->writeln('<error>Failed to copy all templates</error>');
            }
        }

    }

    public function copyContentBlocks()
    {
        $this->output->writeln('<info>Copying Content Blocks</info>');

        $from = base_path('vendor/refineddigital/cms/src/Commands/defaults/app/RefinedCMS/Content');
        $to = app_path('RefinedCMS');

        if (!is_dir($to)) {
            mkdir($to);
        }

        exec('cp -R '.$from.' '.$to);

        $appFile = base_path('bootstrap/providers.php');

        // get the contents of the file
        $appData = file_get_contents($appFile);

        $search = "\n];";
        $replace = "\n\t".'App\RefinedCMS\Content\Providers\ContentServiceProvider::class,';

        $appData = str_replace($search, $replace, $appData);
        $appData .= "\n];";

        file_put_contents($appFile, $appData);
    }

    public function updateGitIgnore()
    {
        // end on a newline so anything appended later starts on its own line
        $content = "\n.idea\n.DS_Store\n/.plan\n";
        $ignore = file_get_contents(base_path('.gitignore'));
        file_put_contents(base_path('.gitignore'), $ignore . $content);
    }

    public function askCpanel()
    {
        // cPanel conversion is irrelevant under DDEV
        if ($this->isDdev) {
            return;
        }

        $helper = $this->getHelper('question');

        $question = new ConfirmationQuestion('Do you want to convert for cPanel?: ', false);
        $answer = $helper->ask($this->input, $this->output, $question);

        if ($answer) {
            $dir = public_path();
            $dirs = explode('/', $dir);
            if ($dirs[sizeof($dirs)-1] !== 'public_html') {
                Artisan::call('refinedCMS:convert-cpanel');
            }
        }
    }

    public function askNpm()
    {
        $this->runCommands(['node -v > .nvmrc']);

        // gitlab can't read .nvmrc, so its build image has to name the version
        $nodeVersion = ltrim(trim(file_get_contents(base_path('.nvmrc'))), 'v');
        $gitlabCi = file_get_contents(base_path('.gitlab-ci.yml'));
        file_put_contents(base_path('.gitlab-ci.yml'), preg_replace('/^(\s*image: node:).*$/m', '${1}'.$nodeVersion, $gitlabCi));

        $helper = $this->getHelper('question');

        $question = new ConfirmationQuestion('Do you want to install npm?: ', false);
        $answer = $helper->ask($this->input, $this->output, $question);

        if ($answer) {
            $this->runCommands(['npm install', 'npm run build']);
        }
    }

    public function publishConfigs()
    {
        Artisan::call('vendor:publish', [
            '--tag' => 'pages'
        ]);
        Artisan::call('vendor:publish', [
            '--tag' => 'colour-set'
        ]);
    }

    public function updatePackageJson()
    {

        $contents = json_decode(file_get_contents(base_path('package.json'), true));

        // ponytail: the app only ever gets these packages, so replace wholesale
        $contents->devDependencies = (object) [
            'concurrently' => '^10.1.0',
            'glob' => '^15.0.0',
            'laravel-vite-plugin' => '3.2.1',
            'postcss-discard-comments' => '^9.0.8',
            'postcss-nested' => '^9.0.1',
            'postcss-preset-env' => '^11.6.3',
            'prettier' => '^3.10.2',
            'vite' => '^8.4.1',
        ];

        $contents->dependencies = (object) [
            '@fancyapps/ui' => '^6.1.15',
            'swiper' => '^14.5.0',
        ];

        // a leftover husky prepare script would fail every npm install now husky is gone
        unset($contents->scripts->prepare);

        $search = [
            '\/'
        ];
        $replace = [
            '/'
        ];

        $jsonContent = json_encode($contents, JSON_PRETTY_PRINT);
        $jsonContent = str_replace($search, $replace, $jsonContent);

        file_put_contents(base_path('package.json'), $jsonContent);
    }

    protected function cleanUpMigrations()
    {
        $filesToDelete = [
            '0001_01_01_000000_create_users_table',
            '0001_01_01_000001_create_cache_table',
            '0001_01_01_000002_create_jobs_table',
        ];

        $path = database_path('migrations');
        foreach ($filesToDelete as $file) {
            $filePath = $path.'/'.$file.'.php';
            if (file_exists($filePath)) {
                unlink($filePath);
            }
        }
    }

    protected function removeWelcomeRoute()
    {
        $file = base_path('routes/web.php');
        $contents = file_get_contents($file);
        $contents = str_replace("Route::get('/', function () {\n    return view('welcome');\n});", '', $contents);
        file_put_contents($file, $contents);
    }

    protected function addErrorHandler()
    {
        $appFile = base_path('bootstrap/app.php');

        // get the contents of the file
        $appData = file_get_contents($appFile);

        if (str_contains($appData, 'refinedErrorHandler()')) {
            return;
        }

        // newer skeletons type the closure (`): void {`), so match with or without the return type
        $appData = preg_replace(
            '/(->withExceptions\(function \(Exceptions \$exceptions\)(?:\s*:\s*void)?\s*\{)/',
            '$1'."\n        ".'refinedErrorHandler()->register($exceptions);',
            $appData,
            1
        );

        file_put_contents($appFile, $appData);
    }

    protected function setCache()
    {
        $this->output->writeln('<info>Updating gitignore to ignore cache</info>');

        $content = "\npublic/page-cache\n";
        $ignore = file_get_contents(base_path('.gitignore'));
        file_put_contents(base_path('.gitignore'), $ignore . $content);

        $this->output->writeln('<info>Writing to .htaccess</info>');

        $contents = file_get_contents(public_path('.htaccess'));
        $search = [
            'RewriteEngine On',
            '# Send Requests To Front Controller...',
        ];

        $replace = [
            "RewriteEngine On

RedirectMatch 404 ^/page-cache",
            "RewriteCond %{REQUEST_URI} ^/?$
    RewriteCond %{DOCUMENT_ROOT}/page-cache/pc__index__pc.html -f
    RewriteRule .? page-cache/pc__index__pc.html [L]
    RewriteCond %{DOCUMENT_ROOT}/page-cache%{REQUEST_URI}.html -f
    RewriteRule . page-cache%{REQUEST_URI}.html [L]

    # Send Requests To Front Controller...",
        ];


        file_put_contents(public_path('.htaccess'), str_replace($search, $replace, $contents));

    }

    protected function setupMailgun()
    {
        $this->output->writeln('<info>Adding Mailgun config</info>');

        // mail.php: add the mailgun mailer to the mailers array (Laravel ships
        // this on fresh installs, so only add it when it isn't already there)
        $mailFile = config_path('mail.php');
        if (file_exists($mailFile)) {
            $mail = file_get_contents($mailFile);
            if (!str_contains($mail, "'mailgun' =>")) {
                // anchor on the top-level (4-space indented) mailers array only —
                // mail.php also has deeper-indented 'mailers' in commented examples
                $replace = "    'mailers' => [\n\n        'mailgun' => [\n            'transport' => 'mailgun',\n        ],";
                $mail = preg_replace('/^    \'mailers\' => \[/m', $replace, $mail, 1);
                file_put_contents($mailFile, $mail);
            }
        }

        // services.php: add the mailgun credentials block
        $servicesFile = config_path('services.php');
        if (file_exists($servicesFile)) {
            $services = file_get_contents($servicesFile);
            if (!str_contains($services, "'mailgun' =>")) {
                $block = "    'mailgun' => [\n        'domain' => env('MAILGUN_DOMAIN'),\n        'secret' => env('MAILGUN_SECRET'),\n        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),\n    ],\n\n";
                // insert before the first top-level service entry
                $services = preg_replace('/(\n)(    \'[a-z]+\' => \[)/', "\n".$block.'$2', $services, 1);
                file_put_contents($servicesFile, $services);
            }
        }
    }

    protected function updateFileStorage()
    {
        $this->output->writeln('<info>Updating filesystem</info>');

        $file = config_path('filesystems.php');

        $filesystem = file_get_contents($file);

        $search = [
            "'root' => storage_path('app/public'),",
            "'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',"
        ];

        $replace = [
            "'root' => storage_path('app/public/uploads'),",
            "'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage/uploads',"
        ];

        $data = str_replace($search, $replace, $filesystem);

        file_put_contents($file, $data);
    }

    /**
     * Run the given commands.
     *
     * @param  array  $commands
     * @return void
     */
    protected function runCommands($commands)
    {
        $process = Process::fromShellCommandline(implode(' && ', $commands), null, null, null, null);

        if ('\\' !== DIRECTORY_SEPARATOR && file_exists('/dev/tty') && is_readable('/dev/tty')) {
            try {
                $process->setTty(true);
            } catch (RuntimeException $e) {
                $this->output->writeln('  <bg=yellow;fg=black> WARN </> '.$e->getMessage().PHP_EOL);
            }
        }

        $process->run(function ($type, $line) {
            $this->output->write('    '.$line);
        });
    }

    /**
     * Detect if DDEV is installed on the project
     *
     * @return bool
     */
    protected function detectDdev()
    {
        // Check if .ddev directory exists
        if (is_dir(base_path('.ddev'))) {
            return true;
        }

        // Check if .ddev/config.yaml exists
        if (file_exists(base_path('.ddev/config.yaml'))) {
            return true;
        }

        return false;
    }

    /**
     * Get the primary DDEV site URL (https://<name>.ddev.site).
     * The project name comes from .ddev/config.yaml, falling back to the
     * project directory name (DDEV's own default).
     *
     * @return string|null
     */
    protected function getDdevUrl()
    {
        $name = null;
        $config = base_path('.ddev/config.yaml');

        if (file_exists($config)) {
            // ponytail: regex over the line, not a YAML parser — config.yaml's
            // name is always a flat top-level scalar
            if (preg_match('/^name:\s*["\']?([^"\'\s]+)/m', file_get_contents($config), $m)) {
                $name = $m[1];
            }
        }

        if (!$name) {
            $name = basename(base_path());
        }

        return $name ? 'https://'.$name.'.ddev.site' : null;
    }

    /**
     * Whether the installer is running inside the DDEV web container (as opposed
     * to on the host machine). DDEV sets IS_DDEV_PROJECT inside the container.
     *
     * @return bool
     */
    protected function isInsideDdevContainer()
    {
        return getenv('IS_DDEV_PROJECT') === 'true';
    }

    /**
     * Build the host string for the raw PDO connection used during install.
     *
     * - Inside the DDEV container: connect to the `db` service on its internal
     *   port (3306) — the host-exposed port and 127.0.0.1 are not reachable here.
     * - On the host with DDEV: connect via 127.0.0.1 and the exposed port.
     * - Otherwise: use the configured DB_HOST/DB_PORT.
     *
     * @return string
     */
    protected function getPdoHost()
    {
        if ($this->isDdev && $this->isInsideDdevContainer()) {
            $host = env('DB_HOST', 'db');
            $port = env('DB_PORT', '3306');

            return $host.($port ? ':'.$port : '');
        }

        if ($this->isDdev) {
            return '127.0.0.1'.($this->dbPort ? ':'.$this->dbPort : '');
        }

        $host = env('DB_HOST');
        $port = env('DB_PORT');

        return $host.($port ? ':'.$port : '');
    }

}
