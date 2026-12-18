param([int]$Minutes = 5, [string]$Out = "q5.wav")
# Synthetic QA lecture audio (Windows SAPI, 11.025 kHz 8-bit mono to stay under the 150 MB upload cap). No real people or content.
Add-Type -AssemblyName System.Speech
$paras = @(
 'Photosynthesis is the process by which green plants convert light energy into chemical energy. In the chloroplast, chlorophyll absorbs sunlight. Water is split, oxygen is released, and carbon dioxide is fixed into glucose during the Calvin cycle. The light dependent reactions produce ATP and NADPH, which power the Calvin cycle.',
 'The French Revolution began in seventeen eighty nine. Economic crisis, unequal taxation and Enlightenment ideas led the Third Estate to form the National Assembly. The storming of the Bastille on July fourteenth became a symbol of the end of absolute monarchy, followed by the Declaration of the Rights of Man.',
 'In computer science, a binary search algorithm finds a target value in a sorted array. It compares the target to the middle element, then discards half of the array each step. Its time complexity is logarithmic, written as big O of log n, which is much faster than linear search for large inputs.',
 'Newton second law states that force equals mass times acceleration. A net force on an object causes it to accelerate in the direction of the force. For example, pushing a cart with twice the force produces twice the acceleration, while doubling the mass halves the acceleration.'
)
$words = $Minutes * 150
$sb = New-Object System.Text.StringBuilder
$i = 0; $count = 0
while ($count -lt $words) {
  $i++
  $p = $paras[($i - 1) % 4]
  [void]$sb.Append("Section $i of this synthetic quality assurance lecture. $p ")
  $count += ($p -split '\s+').Count + 8
}
$s = New-Object System.Speech.Synthesis.SpeechSynthesizer
$s.SelectVoice('Microsoft Zira Desktop'); $s.Rate = 0
$fmt = New-Object System.Speech.AudioFormat.SpeechAudioFormatInfo(11025, [System.Speech.AudioFormat.AudioBitsPerSample]::Eight, [System.Speech.AudioFormat.AudioChannel]::Mono)
$s.SetOutputToWaveFile("$PWD\$Out", $fmt)
$s.Speak($sb.ToString()); $s.Dispose()
$len = (Get-Item "$PWD\$Out").Length
"{0} bytes = {1:N1} min at 11025 B/s" -f $len, ($len / 11025 / 60)
