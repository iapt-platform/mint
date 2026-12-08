<?php

namespace App\Console\Commands;

use App\Models\PaliText;
use App\Models\Tag;
use App\Models\TagMap;
use App\Tools\Tools;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class UpgradePaliTextTag extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'upgrade:palitexttag {--book=} {--data-path=}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'upgrade palitext tag';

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
     * @return int
     */
    public function handle()
    {
        if (Tools::isStop()) {
            return 0;
        }
        $this->info('upgrade pali text tag');
        $startTime = time();

        // 载入csv数据
        if ($this->option('data-path')) {
            $csvFile = $this->option('data-path');
        } else {
            $csvFile = config('mint.path.pali_title') . '/pali_text_tag.csv';
        }
        if (($fp = fopen($csvFile, 'r')) === false) {
            $this->error('can not open csv file. filename=' . $csvFile . PHP_EOL);
            Log::error('can not open csv file. filename=' . $csvFile);
        }
        Log::info('csv load:' . $csvFile);
        $inputRow = 0;
        $tagCount = 0;
        while (($data = fgetcsv($fp, 0, ',')) !== false) {
            $inputRow++;

            // 略过第一行标题行
            if ($inputRow == 1) {
                continue;
            }

            $book = $data[0];
            if (($this->option('book'))) {
                if ($book != (int) $this->option('book')) {
                    continue;
                }
            }
            $para = $data[1];
            $tags = explode(':', $data[4]);
            $paliTextUuid = PaliText::where('book', $book)->where('paragraph', $para)->value('uid');
            if ($paliTextUuid) {
                // 删除旧数据
                $tagMapDelete = TagMap::where('table_name', 'pali_texts')
                    ->where('anchor_id', $paliTextUuid)
                    ->delete();
                foreach ($tags as $key => $tag) {
                    // code...
                    if (! empty($tag)) {
                        $tagRow = Tag::firstOrCreate(['name' => $tag], ['owner_id' => config('mint.admin.root_uuid')]);
                        $tagMap = TagMap::firstOrCreate([
                            'table_name' => 'pali_texts',
                            'anchor_id' => $paliTextUuid,
                            'tag_id' => $tagRow->id,
                        ]);
                        if ($tagMap) {
                            $tagCount++;
                        }
                    }
                }
            } else {
                $this->error("no palitext uuid book=$book para=$para ");
            }
        }
        fclose($fp);
        $this->info(" $inputRow para $tagCount tags  finished. in " . time() - $startTime . 's');
        Log::info("$inputRow para $tagCount tags  finished. in " . time() - $startTime . 's');

        return 0;
    }
}
