<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class ChangeDailyMealStatus extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'status:pending';


    protected $description = 'Deprecated: meal order statuses are no longer reset automatically';

  
    public function __construct()
    {
        parent::__construct();
    }

    
    public function handle(): int
    {
       $this->warn('Meal order statuses now progress from Pending to Processing to Completed and are not reset.');

       return self::SUCCESS;
    }
}
