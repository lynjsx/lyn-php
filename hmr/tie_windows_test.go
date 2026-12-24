package main

import (
	"bufio"
	"os"
	"os/exec"
	"strconv"
	"strings"
	"syscall"
	"testing"
	"time"
	"unsafe"
)

func TestTheJobsLimitsHaveWindowsSize(t *testing.T) {
	want := uintptr(144)
	if unsafe.Sizeof(uintptr(0)) == 4 {
		want = 112
	}
	if got := unsafe.Sizeof(jobExtendedLimits{}); got != want {
		t.Fatalf("JOBOBJECT_EXTENDED_LIMIT_INFORMATION has %d bytes, not %d", want, got)
	}
}

// This test's program starts itself twice: one that starts and ties a second, which only waits.
func TestTheServerEndsWithAProgramThatIsKilled(t *testing.T) {
	switch os.Getenv("LYN_TIE_TEST") {
	case "waits":
		time.Sleep(time.Minute)
		return
	case "starts":
		child := exec.Command(os.Args[0], "-test.run=TestTheServerEndsWithAProgramThatIsKilled")
		child.Env = append(os.Environ(), "LYN_TIE_TEST=waits")
		if err := child.Start(); err != nil {
			t.Fatal(err)
		}
		tieToThis(child.Process)
		os.Stdout.WriteString("pid " + strconv.Itoa(child.Process.Pid) + "\n")
		time.Sleep(time.Minute)
		return
	}
	parent := exec.Command(os.Args[0], "-test.run=TestTheServerEndsWithAProgramThatIsKilled")
	parent.Env = append(os.Environ(), "LYN_TIE_TEST=starts")
	out, err := parent.StdoutPipe()
	if err != nil {
		t.Fatal(err)
	}
	if err := parent.Start(); err != nil {
		t.Fatal(err)
	}
	line, _ := bufio.NewReader(out).ReadString('\n')
	pid, err := strconv.Atoi(strings.TrimSpace(strings.TrimPrefix(line, "pid ")))
	if err != nil {
		t.Fatalf("no pid in %q", line)
	}
	handle, err := syscall.OpenProcess(syscall.SYNCHRONIZE, false, uint32(pid))
	if err != nil {
		t.Fatal(err)
	}
	defer syscall.CloseHandle(handle)
	_ = parent.Process.Kill()
	_ = parent.Wait()
	if event, _ := syscall.WaitForSingleObject(handle, 10_000); event != syscall.WAIT_OBJECT_0 {
		t.Fatal("the second program still runs 10 seconds after the first was killed")
	}
}
